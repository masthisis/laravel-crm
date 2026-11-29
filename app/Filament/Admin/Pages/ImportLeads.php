<?php

namespace App\Filament\Admin\Pages;

use App\Models\LeadImportBatch;
use App\Models\LeadSource;
use App\Services\Leads\DuplicateFileException;
use App\Services\Leads\LeadFileImporter;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * «ورود از فایل» (spec 05 §6): a CSV/Excel list becomes entries of an
 * existing source; only the sales manager may create a new source for
 * it. Referring the imported leads happens in the lead list.
 */
class ImportLeads extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-arrow-up-tray';

    protected static ?string $navigationLabel = 'ورود از فایل';

    protected static ?string $title = 'ورود از فایل';

    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.admin.pages.import-leads';

    public ?int $batchId = null;

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('leads.import');
    }

    /** @return Collection<int, LeadImportBatch> «سوابق ورود فایل» */
    public function getBatches(): Collection
    {
        return LeadImportBatch::query()->with('source')->latest('id')->limit(15)->get();
    }

    protected function getHeaderActions(): array
    {
        $canCreateSource = (bool) auth()->user()?->can('sources.manage');

        return [
            Action::make('import')
                ->label('ورود از فایل')
                ->icon('heroicon-m-arrow-up-tray')
                ->form([
                    FileUpload::make('file')->label('فایل CSV یا اکسل')
                        ->disk('local')->directory('imports')->storeFileNamesIn('file_name')
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel',
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.oasis.opendocument.spreadsheet'])
                        ->maxSize(10240)->required()
                        ->helperText('ستون شماره موبایل الزامی است؛ ستون‌های دیگر به عنوان اطلاعات تکمیلی ذخیره می‌شوند.'),
                    Select::make('source_id')->label('منبع لید')
                        ->options(fn () => LeadSource::query()->where('driver', LeadSource::DRIVER_STORED)->where('is_active', true)->orderBy('sort')->pluck('name', 'id'))
                        ->searchable()
                        ->required(fn (Get $get) => blank($get('new_source')))
                        ->disabled(fn (Get $get) => filled($get('new_source'))),
                    TextInput::make('new_source')->label('منبع سفارشی جدید')->placeholder('نام منبع')
                        ->visible($canCreateSource)->maxLength(100),
                    Checkbox::make('confirm_repeat')->label('این فایل قبلاً ثبت شده است؛ برای ثبت دوباره، گزینهٔ تأیید را بزنید.'),
                ])
                ->action(function (array $data) use ($canCreateSource) {
                    $importer = app(LeadFileImporter::class);
                    $path = Storage::disk('local')->path($data['file']);
                    $clientName = (string) ($data['file_name'] ?? basename($data['file']));
                    $format = strtolower(pathinfo($clientName, PATHINFO_EXTENSION)) ?: 'csv';

                    try {
                        $preview = $importer->preview($path, $clientName, $format);
                        $source = $canCreateSource && filled($data['new_source'] ?? null)
                            ? $importer->createCustomSource(trim($data['new_source']), null, null, $preview['extra'])
                            : LeadSource::query()->findOrFail((int) $data['source_id']);

                        // Only registers the batch; the rows are imported chunk by chunk (step()).
                        $batch = $importer->start($path, $clientName, $format, $source, $preview['mapping'], $preview['extra'],
                            auth()->id(), (bool) ($data['confirm_repeat'] ?? false));
                    } catch (DuplicateFileException) {
                        Notification::make()->title('این فایل قبلاً ثبت شده است؛ برای ثبت دوباره، گزینهٔ تأیید را بزنید.')->warning()->send();

                        return;
                    } catch (RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    } finally {
                        Storage::disk('local')->delete($data['file']);
                    }

                    $this->batchId = $batch->id;
                }),
        ];
    }

    /** The admin's unfinished import (resumes after leaving the page). */
    public function mount(): void
    {
        $this->batchId = LeadImportBatch::query()->where('admin_id', auth()->id())
            ->where('status', LeadFileImporter::RUNNING)->latest('id')->value('id');
    }

    public function getActiveBatch(): ?LeadImportBatch
    {
        return $this->batchId ? LeadImportBatch::query()->whereKey($this->batchId)->where('status', LeadFileImporter::RUNNING)->first() : null;
    }

    /** One bounded chunk; the view calls it again until the batch is done («تلاش دوباره» calls it after an error). */
    public function step(): void
    {
        $batch = $this->getActiveBatch();
        if ($batch === null) {
            $this->batchId = null;

            return;
        }

        $batch = app(LeadFileImporter::class)->processChunk($batch);

        if ($batch->status === LeadFileImporter::DONE) {
            $this->batchId = null;
            Notification::make()
                ->title($batch->inserted.' لید (شامل '.$batch->returning_leads.' لید بازگشتی) — نامعتبر: '.$batch->invalid)
                ->body('لیدها در «لیدها» برای ارجاع آماده‌اند.')
                ->success()->send();
        }
    }
}
