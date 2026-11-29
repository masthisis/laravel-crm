<?php

namespace App\Filament\Admin\Pages;

use App\Services\Intake\InitialImportService;
use App\Services\Legacy\LegacyDisabled;
use App\Services\Legacy\LegacyQueryTimeout;
use App\Services\Legacy\LegacyReferralImporter;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Cache;

/**
 * «ورود اولیه داده‌ها» (developer only): the one-time imports run after a
 * deployment, one queued job per step, with progress and errors. The
 * minute poll takes over each step once it has finished. «ورود اولیه
 * داده‌ها» is a new term (no legacy screen does this) and needs confirmation.
 */
class InitialImports extends Page
{
    protected static ?string $navigationGroup = 'مدیریت';

    protected static ?string $navigationIcon = 'heroicon-o-archive-box-arrow-down';

    protected static ?string $navigationLabel = 'ورود اولیه داده‌ها';

    protected static ?string $title = 'ورود اولیه داده‌ها';

    protected static ?int $navigationSort = 90;

    protected static string $view = 'filament.admin.pages.initial-imports';

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('system.imports');
    }

    /** @return list<array{key: string, label: string, position: int, max: ?int, copied: int, started_at: mixed, finished_at: mixed, error: ?string, running: bool}> */
    public function getRows(): array
    {
        $imports = app(InitialImportService::class);
        $rows = [];
        foreach ($imports->steps() as $key => $step) {
            $state = $imports->state($key);
            $rows[] = [
                'key' => $key,
                'label' => $step['label'],
                'position' => $imports->position($key),
                'max' => $this->maxId($imports, $key),
                'copied' => (int) $state?->copied,
                'started_at' => $state?->started_at,
                'finished_at' => $imports->finishedAt($key),
                'error' => $state?->last_error,
                'running' => $imports->isRunning($key),
            ];
        }

        return $rows;
    }

    /** @return array<string, string> old CRM users not imported: username => reason */
    public function getSkippedOperators(): array
    {
        return app(InitialImportService::class)->skippedOperators();
    }

    /** @return array<string, int> imported referrals whose extension has no CRM user */
    public function getUnmappedExtens(): array
    {
        return app(LegacyReferralImporter::class)->unmappedExtens();
    }

    public function run(string $step): void
    {
        try {
            $started = app(InitialImportService::class)->start($step);
        } catch (LegacyDisabled $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $started
            ? Notification::make()->title('در صف اجرا قرار گرفت.')->success()->send()
            : Notification::make()->title('این مرحله در حال اجراست.')->warning()->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('runAll')
                ->label('اجرای همه')
                ->requiresConfirmation()
                ->modalDescription('همه مرحله‌هایی که تمام نشده‌اند در صف قرار می‌گیرند. اجرای دوباره چیزی را تکراری نمی‌کند.')
                ->action(function () {
                    $imports = app(InitialImportService::class);
                    foreach (array_keys($imports->steps()) as $step) {
                        if ($imports->finishedAt($step) === null) {
                            $this->run($step);
                        }
                    }
                }),
        ];
    }

    /** One MAX(id) per table per minute, not per page refresh. */
    private function maxId(InitialImportService $imports, string $step): ?int
    {
        try {
            return Cache::remember('initial-import-max:'.$step, 60, fn () => $imports->maxId($step));
        } catch (LegacyDisabled|LegacyQueryTimeout) {
            return null;
        }
    }
}
