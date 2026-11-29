<?php

use App\Filament\Admin\Pages\ImportLeads;
use App\Models\LeadEntry;
use App\Models\LeadImportBatch;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Leads\CaptureResult;
use App\Services\Leads\LeadCaptureService;
use App\Services\Leads\LeadFileImporter;
use App\Services\Leads\LegacyUserLinker;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/** Chunked file import: bounded requests, resumable, idempotent. */
function bigCsv(int $rows): string
{
    $path = storage_path('framework/testing/chunk-'.uniqid().'.csv');
    @mkdir(dirname($path), 0777, true);
    $csv = "phone,name\n";
    for ($i = 0; $i < $rows; $i++) {
        $csv .= '9'.str_pad((string) (121000000 + $i), 9, '0', STR_PAD_LEFT).",n{$i}\n";
    }
    file_put_contents($path, $csv);

    return $path;
}

beforeEach(function () {
    $this->importer = app(LeadFileImporter::class);
    $this->source = LeadSource::factory()->create(['driver' => 'stored', 'importable' => true]);
});

it('imports a file larger than one chunk over several calls with correct totals', function () {
    $path = bigCsv(25);
    $batch = $this->importer->start($path, 'big.csv', 'csv', $this->source);
    expect($batch->total)->toBe(25)->and($batch->status)->toBe('running')->and($batch->row_offset)->toBe(0);

    $calls = 0;
    while ($batch->status === 'running') {
        $batch = $this->importer->processChunk($batch, 10);
        $calls++;
    }

    expect($calls)->toBe(3)
        ->and($batch->row_offset)->toBe(25)->and($batch->inserted)->toBe(25)
        ->and(LeadEntry::query()->where('import_batch_id', $batch->id)->count())->toBe(25);
    Storage::disk('local')->assertMissing($batch->stored_path);
    @unlink($path);
});

it('resumes after an interrupted run without duplicating rows', function () {
    $path = bigCsv(12);
    $batch = $this->importer->start($path, 'big.csv', 'csv', $this->source);
    $batch = $this->importer->processChunk($batch, 5);

    // The request died after storing rows but before saving progress: replay from offset 0.
    LeadImportBatch::query()->whereKey($batch->id)->update(['row_offset' => 0, 'inserted' => 0]);
    $batch = LeadImportBatch::query()->find($batch->id);
    while ($batch->status === 'running') {
        $batch = $this->importer->processChunk($batch, 5);
    }

    expect(LeadEntry::query()->where('import_batch_id', $batch->id)->count())->toBe(12)
        ->and($batch->row_offset)->toBe(12);
    @unlink($path);
});

it('keeps in-file repeat detection across chunks', function () {
    $path = storage_path('framework/testing/rep.csv');
    file_put_contents($path, "phone,name\n9121234567,Ali\n9129876543,Sara\n9121234567,Ali\n");
    $batch = $this->importer->start($path, 'rep.csv', 'csv', $this->source);
    while ($batch->status === 'running') {
        $batch = $this->importer->processChunk($batch, 1);
    }

    expect($batch->inserted)->toBe(2)->and($batch->duplicates)->toBe(1)->and($batch->errors[0]['repeats_row'])->toBe(2);
    @unlink($path);
});

it('reports a failed chunk and can retry it', function () {
    $path = bigCsv(6);
    $batch = $this->importer->start($path, 'big.csv', 'csv', $this->source);
    $batch = $this->importer->processChunk($batch, 3);

    $disk = Storage::disk('local');
    $saved = $disk->get($batch->stored_path);
    $disk->delete($batch->stored_path); // the work file vanishes mid-import
    $batch = $this->importer->processChunk($batch, 3);
    expect($batch->last_error)->not->toBeNull()->and($batch->status)->toBe('running')->and($batch->row_offset)->toBe(3);

    $disk->put($batch->stored_path, $saved);
    $batch = $this->importer->processChunk($batch, 3);
    expect($batch->last_error)->toBeNull()->and($batch->status)->toBe('done')->and($batch->inserted)->toBe(6);
    @unlink($path);
});

it('retries rows a lost DB connection interrupted instead of skipping them as row errors', function () {
    // Row 2 (file line 3) hits a dropped connection once, then saves normally.
    app()->instance(LeadCaptureService::class, new class(app(LegacyUserLinker::class)) extends LeadCaptureService
    {
        public int $fails = 1;

        public function capture(string|LeadSource $source, array $row): CaptureResult
        {
            if ($this->fails > 0 && str_ends_with((string) ($row['origin_ref'] ?? ''), ':3')) {
                $this->fails--;
                throw new QueryException('pgsql', 'insert', [], tap(new PDOException('server closed the connection'), fn ($e) => $e->errorInfo = ['08006', 7, 'x']));
            }

            return parent::capture($source, $row);
        }
    });
    $importer = app(LeadFileImporter::class);
    $path = bigCsv(4);
    $batch = $importer->start($path, 'big.csv', 'csv', $this->source);

    $batch = $importer->processChunk($batch, 10);
    expect($batch->last_error)->not->toBeNull()->and($batch->row_offset)->toBe(0); // progress not saved

    $batch = $importer->processChunk($batch, 10);
    // Row 1 was stored before the drop, so the retry sees it as already captured: every row is in, none is an error.
    expect($batch->status)->toBe('done')->and($batch->errors)->toBeNull()
        ->and(LeadEntry::query()->where('import_batch_id', $batch->id)->count())->toBe(4);
    @unlink($path);
});

it('drives the page chunk by chunk, shows the error with a retry and the final notification', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create()->assignRole('sales_manager');
    $this->actingAs($user);
    $path = bigCsv(4);
    $batch = $this->importer->start($path, 'big.csv', 'csv', $this->source, [], [], $user->id);

    $disk = Storage::disk('local');
    $saved = $disk->get($batch->stored_path);
    $disk->delete($batch->stored_path);

    // Resumes on mount; the failing chunk shows the error and the retry button, not a server error.
    $page = Livewire::test(ImportLeads::class)->assertSet('batchId', $batch->id)->call('step')
        ->assertSee('تلاش دوباره')->assertSet('batchId', $batch->id);

    $disk->put($batch->stored_path, $saved);
    $page->call('step')->assertSet('batchId', null)->assertNotified();
    expect($batch->refresh()->status)->toBe('done')->and($batch->inserted)->toBe(4);
    @unlink($path);
});

it('does not run the same chunk twice when two requests overlap', function () {
    $path = bigCsv(5);
    $batch = $this->importer->start($path, 'big.csv', 'csv', $this->source);

    $lock = Cache::lock('lead-import-'.$batch->id, 60);
    $lock->get();
    expect($this->importer->processChunk($batch, 5)->row_offset)->toBe(0)
        ->and(LeadEntry::query()->count())->toBe(0);
    $lock->release();

    expect($this->importer->processChunk($batch, 5)->inserted)->toBe(5);
    @unlink($path);
});
