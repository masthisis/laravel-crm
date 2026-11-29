<?php

namespace App\Filament\Admin\Clusters;

use Filament\Clusters\Cluster;

/**
 * «تنظیمات پنل»: technical configuration for the developer only (legacy DB connection and other
 * settings, integrations, sync runs). Kept out of the sidebar and reached from the user menu.
 */
class PanelSettings extends Cluster
{
    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationLabel = 'تنظیمات پنل';

    protected static ?string $clusterBreadcrumb = 'تنظیمات پنل';

    protected static ?string $slug = 'settings';

    // Reached only from the user menu, never the sidebar.
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    // Empty cluster (no accessible child page) must 403, not render blank.
    public static function canAccess(): bool
    {
        return static::canAccessClusteredComponents();
    }
}
