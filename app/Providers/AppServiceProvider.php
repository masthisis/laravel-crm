<?php

namespace App\Providers;

use App\Services\Capture\CaptureChannelRegistry;
use App\Services\Capture\Channels\FormEmbedChannel;
use App\Services\Capture\Channels\ManualChannel;
use App\Services\Capture\Channels\WebhookChannel;
use App\Support\CrmSettings;
use Filament\Forms\Components\Field;
use Filament\Infolists\Components\Entry;
use Filament\Tables\Columns\Column;
use Filament\Tables\Filters\BaseFilter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped singleton: one instance per request/job, so the
        // commission rule set is loaded once and memoized for every

        // Capture channels — third parties append their own via
        // CaptureChannelRegistry::extend() from a service provider.
        $this->app->afterResolving(CaptureChannelRegistry::class, function (CaptureChannelRegistry $registry): void {
            $registry
                ->extend(WebhookChannel::class)
                ->extend(FormEmbedChannel::class)
                ->extend(ManualChannel::class);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Settings the developer saved in the panel override .env (legacy DB, PWA, SMS…).
        CrmSettings::apply();

        // Persian UI everywhere (spec 01 §1.2): Filament renders RTL
        // automatically for RTL locales.
        app()->setLocale(config('app.locale', 'fa'));

        // Auto-generated labels (field/column names) are looked up in lang/fa.json.
        Field::configureUsing(fn (Field $c) => $c->translateLabel());
        Column::configureUsing(fn (Column $c) => $c->translateLabel());
        BaseFilter::configureUsing(fn (BaseFilter $c) => $c->translateLabel());
        Entry::configureUsing(fn (Entry $c) => $c->translateLabel());

    }
}
