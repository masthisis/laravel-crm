<?php

namespace App\Services\Leads;

use App\Models\LeadImportBatch;
use App\Models\LeadSource;
use App\Support\Jalali;
use App\Support\PhoneNormalizer;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Lead file import (spec 05 §6): csv/txt/xlsx/ods, automatic header-alias
 * column mapping (Persian aliases included), up to 12 extra payload
 * columns, returning-not-duplicate semantics, exact in-file repeats
 * skipped, invalid reasons kept, SHA-1 repeat-file warning, optional
 * custom source creation at commit time.
 */
class LeadFileImporter
{
    /** Header aliases: field → accepted header texts. */
    private const ALIASES = [
        'phone' => ['phone', 'mobile', 'tel', 'cell', 'شماره', 'موبایل', 'تلفن', 'شماره تماس', 'شماره موبایل', 'تلفن همراه'],
        'name' => ['name', 'first name', 'full name', 'نام', 'نام و نام خانوادگی', 'اسم'],
        'family' => ['family', 'last name', 'surname', 'نام خانوادگی', 'فامیل'],
        'captured_at' => ['date', 'created_at', 'تاریخ', 'تاریخ ثبت'],
    ];

    public const MAX_EXTRA_COLUMNS = 12;

    public const RUNNING = 'running';

    public const DONE = 'done';

    /** One request imports at most this many rows / seconds. */
    public const CHUNK_ROWS = 300;

    public const CHUNK_SECONDS = 4.0;

    public function __construct(
        private readonly LeadCaptureService $capture,
    ) {}

    /**
     * Parse + auto-map. Returns a preview for the admin to adjust.
     *
     * @return array{format: string, headers: list<string>, rows: list<array<string, mixed>>, mapping: array<string, int|null>, extra: list<string>}
     */
    public function preview(string $path, string $clientName, string $format): array
    {
        $rows = $this->head($path, $format, 11);

        $headers = [];
        foreach ($rows[0] ?? [] as $cell) {
            $headers[] = (string) $cell;
        }

        $mapping = $this->autoMap($headers);
        $extra = $this->extraColumns($headers, $mapping);

        $bodyRows = [];
        foreach (array_slice($rows, 1, 10) as $row) {
            $bodyRows[] = $this->cellsToRecord($row, $headers);
        }

        return [
            'format' => $format,
            'headers' => $headers,
            'rows' => $bodyRows,
            'mapping' => $mapping,
            'extra' => $extra,
        ];
    }

    /**
     * Whole import in one call (console / tests): start + every chunk.
     *
     * @param  array<string, int|null>  $mapping  field → column index
     * @param  list<string>  $extra  extra payload column headers
     */
    public function commit(
        string $path,
        string $clientName,
        string $format,
        string|int|LeadSource $source,
        array $mapping = [],
        array $extra = [],
        ?int $adminId = null,
        bool $confirmDuplicateFile = false,
    ): LeadImportBatch {
        $batch = $this->start($path, $clientName, $format, $source, $mapping, $extra, $adminId, $confirmDuplicateFile);

        while ($batch->status === self::RUNNING && $batch->last_error === null) {
            $batch = $this->processChunk($batch, PHP_INT_MAX, PHP_FLOAT_MAX);
        }

        if ($batch->last_error !== null) {
            throw new RuntimeException($batch->last_error);
        }

        return $batch;
    }

    /**
     * Step 1 of a chunked import: warn on a repeated file, keep a streamable
     * work copy, count the rows once and create the running batch (offset 0).
     *
     * @param  array<string, int|null>  $mapping
     * @param  list<string>  $extra
     */
    public function start(
        string $path,
        string $clientName,
        string $format,
        string|int|LeadSource $source,
        array $mapping = [],
        array $extra = [],
        ?int $adminId = null,
        bool $confirmDuplicateFile = false,
    ): LeadImportBatch {
        $source = $source instanceof LeadSource ? $source : LeadSource::query()->where('slug', $source)->firstOrFail();

        if ($source->driver !== LeadSource::DRIVER_STORED) {
            throw new RuntimeException('فقط منابع ذخیره‌شده درون‌ریزی را می‌پذیرند');
        }

        $fileHash = sha1_file($path) ?: null;

        $previous = LeadImportBatch::query()
            ->where('source_id', $source->id)
            ->where('file_hash', $fileHash)
            ->exists();

        if ($previous && ! $confirmDuplicateFile) {
            throw new DuplicateFileException($fileHash ?? '');
        }

        // csv/txt are streamed as they are; xlsx/ods are parsed once into a csv work copy.
        $work = 'imports/work-'.Str::uuid().'.csv';
        $workPath = Storage::disk('local')->path($work);
        @mkdir(dirname($workPath), 0775, true);
        try {
            if (in_array(strtolower($format), ['csv', 'txt'], true)) {
                copy($path, $workPath);
            } else {
                FileSheets::writeCsv(FileSheets::read($path, $format)[0] ?? [], $workPath);
            }

            $headers = [];
            $total = -1; // the header is not a data row
            foreach (FileSheets::csvRows($workPath) as $i => $cells) {
                if ($i === 0) {
                    $headers = array_map(static fn ($c) => (string) $c, $cells);
                }
                $total++;
            }
        } catch (Throwable $e) {
            @unlink($workPath);
            throw $e instanceof RuntimeException ? $e : new RuntimeException('فایل خوانده نشد', 0, $e);
        }

        $mapping = $mapping === [] ? $this->autoMap($headers) : $mapping;

        return LeadImportBatch::create([
            'source_id' => $source->id,
            'file_name' => $clientName,
            'format' => $format,
            'file_hash' => $fileHash,
            'admin_id' => $adminId,
            'status' => self::RUNNING,
            'stored_path' => $work,
            'mapping' => $mapping,
            'extra' => $extra,
            'total' => max($total, 0),
        ])->refresh(); // column defaults (offset, counters)
    }

    /**
     * Step 2, repeated until done: import the next rows from `row_offset`,
     * stopping after $maxRows or $budget seconds. A failure is kept in
     * `last_error` (never thrown) so the page can offer a retry; rows already
     * stored are skipped on retry by the (source, origin_ref) unique key.
     */
    public function processChunk(LeadImportBatch $batch, int $maxRows = self::CHUNK_ROWS, float $budget = self::CHUNK_SECONDS): LeadImportBatch
    {
        // Two overlapping requests (double click, two tabs) must not run the same rows: the loser just returns.
        $lock = Cache::lock('lead-import-'.$batch->id, 60);
        if (! $lock->get()) {
            return $batch->refresh();
        }

        try {
            return $this->runChunk($batch->refresh(), $maxRows, $budget);
        } finally {
            $lock->release();
        }
    }

    private function runChunk(LeadImportBatch $batch, int $maxRows, float $budget): LeadImportBatch
    {
        if ($batch->status !== self::RUNNING) {
            return $batch;
        }

        $deadline = microtime(true) + $budget;
        $disk = Storage::disk('local');
        $seenPath = 'imports/seen-'.$batch->id.'.json';
        $seen = $disk->exists($seenPath) ? (array) json_decode((string) $disk->get($seenPath), true) : []; // fingerprint => first row
        $counts = ['inserted' => 0, 'returning' => 0, 'duplicates' => 0, 'invalid' => 0];
        $errors = (array) $batch->errors;
        $offset = $batch->row_offset;
        $processed = 0;

        try {
            $source = LeadSource::query()->findOrFail($batch->source_id);
            $mapping = (array) $batch->mapping;
            $extra = (array) $batch->extra;
            $headers = [];

            foreach (FileSheets::csvRows($disk->path((string) $batch->stored_path)) as $i => $cells) {
                if ($i === 0) {
                    $headers = array_map(static fn ($c) => (string) $c, $cells);

                    continue;
                }
                if ($i <= $batch->row_offset) {
                    continue;
                }
                if ($processed >= $maxRows || microtime(true) >= $deadline) {
                    break;
                }

                $rowNumber = $i + 1;
                $processed++;
                $offset = $i;
                $record = $this->cellsToRecord($cells, $headers, $mapping, $extra, $batch->id, $rowNumber);
                $canonical = PhoneNormalizer::canonical($record['phone'] ?? null);

                $key = md5(($canonical ?? ($record['phone'] ?? '')).'|'.md5(serialize([
                    'phone' => $canonical,
                    'name' => $record['name'] ?? null,
                    'family' => $record['family'] ?? null,
                    'payload' => $record['payload'] ?? [],
                ])));

                if (isset($seen[$key])) {
                    // Only an exact repeat of an earlier row of the same file is skipped.
                    $counts['duplicates']++;
                    $errors[] = ['row' => $rowNumber, 'phone' => $canonical, 'reason' => 'in_file_repeat', 'repeats_row' => $seen[$key]];

                    continue;
                }
                $seen[$key] = $rowNumber;

                try {
                    // Invalid phones are stored as flagged entries by the capture service.
                    $result = $this->capture->capture($source, $record);
                } catch (Throwable $e) {
                    // A lost connection, deadlock or DB shutdown says nothing about the row: fail the chunk so its
                    // offset is not saved and the retry reads these rows again (origin_ref keeps that idempotent).
                    if (self::isTransient($e)) {
                        throw $e;
                    }
                    $errors[] = ['row' => $rowNumber, 'phone' => $canonical, 'reason' => $e->getMessage()];

                    continue;
                }

                if ($result->status === CaptureResult::INVALID_PHONE) {
                    $errors[] = ['row' => $rowNumber, 'phone' => $record['phone'], 'reason' => 'invalid_phone'];
                }

                match ($result->status) {
                    CaptureResult::CAPTURED => $counts['inserted']++,
                    CaptureResult::RETURNING => $counts['returning']++,
                    CaptureResult::INVALID_PHONE => $counts['invalid']++,
                    default => $counts['duplicates']++,
                };
            }

            $disk->put($seenPath, json_encode($seen));
            $done = $offset >= $batch->total;
            $batch->fill([
                'row_offset' => $offset,
                'inserted' => $batch->inserted + $counts['inserted'],
                'returning_leads' => $batch->returning_leads + $counts['returning'],
                'duplicates' => $batch->duplicates + $counts['duplicates'],
                'invalid' => $batch->invalid + $counts['invalid'],
                'errors' => $errors === [] ? null : array_slice($errors, 0, 200),
                'last_error' => null,
                'status' => $done ? self::DONE : self::RUNNING,
            ])->save();

            if ($done) {
                $disk->delete([(string) $batch->stored_path, $seenPath]);
            }
        } catch (Throwable $e) {
            report($e);
            $batch->forceFill(['last_error' => 'ورود فایل با خطا روبه‌رو شد؛ دوباره تلاش کنید.'])->save();
        }

        return $batch;
    }

    /** SQLSTATE classes 08 (connection), 40 (deadlock / serialization) and 57 (operator intervention). */
    private static function isTransient(Throwable $e): bool
    {
        return $e instanceof QueryException && in_array(substr((string) ($e->errorInfo[0] ?? $e->getCode()), 0, 2), ['08', '40', '57'], true);
    }

    /** Create a custom source during commit (05 §2 / §6). */
    public function createCustomSource(string $name, ?string $leadTypeSlug, ?string $color, array $columns = []): LeadSource
    {
        return LeadSource::create([
            'name' => $name,
            'slug' => 'custom_'.Str::lower(Str::random(12)),
            'type' => 'manual',
            'color' => $color ?? '#6366f1',
            'kind' => LeadSource::KIND_CUSTOM,
            'driver' => LeadSource::DRIVER_STORED,
            'crm_lead_type' => $leadTypeSlug ?? 'lead_from_admin',
            'config' => ['columns' => $columns],
            'importable' => true,
            'sort' => 500,
        ]);
    }

    /**
     * First $n rows without loading the whole file (csv is streamed).
     *
     * @return list<list<string|null>>
     */
    private function head(string $path, string $format, int $n): array
    {
        if (! in_array(strtolower($format), ['csv', 'txt'], true)) {
            return array_slice(FileSheets::read($path, $format)[0] ?? [], 0, $n);
        }

        $rows = [];
        foreach (FileSheets::csvRows($path) as $row) {
            $rows[] = $row;
            if (count($rows) >= $n) {
                break;
            }
        }

        return $rows;
    }

    /** @param list<string> $headers @param array<string, int|null> $mapping @return list<string> */
    private function extraColumns(array $headers, array $mapping): array
    {
        $extra = [];
        foreach ($headers as $i => $header) {
            if (! in_array($i, array_filter($mapping, static fn ($v) => $v !== null), true) && $header !== '' && count($extra) < self::MAX_EXTRA_COLUMNS) {
                $extra[] = $header;
            }
        }

        return $extra;
    }

    /** @param list<string> $headers */
    private function autoMap(array $headers): array
    {
        $mapping = ['phone' => null, 'name' => null, 'family' => null, 'captured_at' => null];

        foreach ($headers as $index => $header) {
            $normalized = trim(mb_strtolower(trim((string) $header)));
            foreach (self::ALIASES as $field => $aliases) {
                if ($mapping[$field] === null && in_array($normalized, $aliases, true)) {
                    $mapping[$field] = $index;
                }
            }
        }

        return $mapping;
    }

    /**
     * @param  list<string|null>  $cells
     * @param  array<string, int|null>  $mapping
     * @return array<string, mixed>
     */
    private function cellsToRecord(array $cells, array $headers, array $mapping = [], array $extra = [], ?int $batchId = null, ?int $rowNumber = null): array
    {
        $record = [];
        foreach ($mapping as $field => $index) {
            if ($index !== null) {
                $record[$field] = $cells[$index] ?? null;
            }
        }

        $payload = [];
        if ($extra !== []) {
            foreach ($headers as $i => $header) {
                if (in_array($header, $extra, true)) {
                    $payload[$header] = $cells[$i] ?? null;
                }
            }
        }

        return [
            'phone' => isset($record['phone']) ? (string) $record['phone'] : null,
            'name' => $record['name'] ?? null,
            'family' => $record['family'] ?? null,
            'captured_at' => isset($record['captured_at']) ? $this->parseDate($record['captured_at']) : null,
            'payload' => $payload,
            'origin_ref' => $batchId !== null && $rowNumber !== null ? 'import:'.$batchId.':'.$rowNumber : null,
            'import_batch_id' => $batchId,
        ];
    }

    private function parseDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $value = trim($value);

        try {
            // Jalali "1405/08/30" or Gregorian.
            if (preg_match('/^\d{4}\/\d{1,2}\/\d{1,2}/', $value)) {
                return Jalali::parse($value)?->toDateTimeString();
            }

            return Date::parse($value)->toDateTimeString();
        } catch (Throwable) {
            return null;
        }
    }
}
