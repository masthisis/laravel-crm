<?php

namespace App\Jobs;

use App\Filament\Admin\Pages\InitialImports;
use App\Models\User;
use App\Services\Intake\InitialImportService;
use Filament\Notifications\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Runs one step of the one-time imports for a short time budget, then
 * queues itself again until the step is done. Short runs stay well under
 * the queue's retry_after, so a long import is never picked up twice.
 */
class RunInitialImport implements ShouldQueue
{
    use Queueable;

    /** Errors are recorded on the step and shown on the page; a retry starts from the saved cursor. */
    public int $tries = 1;

    public function __construct(
        public string $step,
        public float $budgetSeconds = 40.0,
    ) {}

    /** A live notification to everyone who runs the imports (the developer role). */
    private function tellDevelopers(InitialImportService $imports, string $title, string $body, string $color): void
    {
        $developers = User::permission('system.imports')->where('is_active', true)->get();
        if ($developers->isEmpty()) {
            return;
        }

        Notification::make()
            ->title(sprintf($title, $imports->steps()[$this->step]['label'] ?? $this->step))
            ->body($body)
            ->color($color)
            ->icon($color === 'danger' ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-check-circle')
            ->actions([Action::make('open')->label('ورود اولیه داده‌ها')->url(InitialImports::getUrl(panel: 'admin'))])
            ->sendToDatabase($developers, isEventDispatched: true);
    }

    public function handle(InitialImportService $imports): void
    {
        $lock = Cache::lock('initial-import:'.$this->step, 120);
        if (! $lock->get()) {
            return; // another run of this step holds it
        }

        $chunk = ['processed' => 0, 'done' => true];
        $ran = false;
        try {
            if (! $imports->isRunning($this->step)) {
                return; // finished, failed or never started
            }

            $ran = true;
            $deadline = microtime(true) + $this->budgetSeconds;
            do {
                $chunk = $imports->runChunk($this->step);
                $imports->recordProgress($this->step, $chunk['processed'], $chunk['done']);
            } while (! $chunk['done'] && microtime(true) < $deadline);
        } catch (Throwable $e) {
            report($e);
            $imports->recordError($this->step, $e->getMessage());
            $this->tellDevelopers($imports, 'خطا در «%s»', $e->getMessage(), 'danger');

            return;
        } finally {
            $lock->release();
        }

        if (! $chunk['done']) {
            self::dispatch($this->step, $this->budgetSeconds);
        } elseif ($ran) {
            $this->tellDevelopers($imports, '«%s» تمام شد', number_format((int) $imports->state($this->step)?->copied).' ردیف', 'success');
        }
    }
}
