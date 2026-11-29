<?php

namespace App\Support;

use Filament\Enums\ThemeMode;
use Filament\FontProviders\LocalFontProvider;
use Filament\Panel;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;

/**
 * One colour definition for both panels, taken from the analytics dashboard palette so the CRM and the
 * analytics panel look the same. Filament paints light pages with gray-50, dark pages with gray-950 and
 * dark cards with gray-900; those shades are the analytics page/surface tokens. primary-600 (light) and
 * primary-400 (dark) are the analytics accent in each mode.
 * Contrast (WCAG AA, 4.5:1 for text): gray-600 on gray-50 7.6:1, gray-500 on gray-900 4.6:1,
 * white on primary-600 4.6:1.
 */
final class Theme
{
    /** The analytics look shared by both panels: Vite theme, dark default, brand, topbar pieces, login toggle. */
    public static function apply(Panel $panel): Panel
    {
        return $panel
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->colors(['primary' => self::primary(), 'gray' => self::gray(), 'info' => Color::Blue])
            ->font('Vazirmatn', url: asset('fonts/vazirmatn.css'), provider: LocalFontProvider::class)
            ->favicon(asset('favicon.svg'))
            ->defaultThemeMode(ThemeMode::Dark)
            ->sidebarWidth('16rem')
            ->brandLogo(fn (): View => view('filament.shell.brand'))
            ->defaultAvatarProvider(GradientAvatar::class)
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn (): string => '<link rel="stylesheet" href="'.asset('css/jalali-picker.css').'?v=2">')
            ->renderHook(PanelsRenderHook::SCRIPTS_BEFORE, fn (): View => view('filament.shell.scripts'))
            ->renderHook(PanelsRenderHook::TOPBAR_START, fn (): View => view('filament.shell.live'))
            ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, fn (): View => view('filament.shell.user-before'))
            ->renderHook(PanelsRenderHook::USER_MENU_AFTER, fn (): View => view('filament.shell.user-after'))
            // Outside the login card: its backdrop blur would trap a fixed-position button inside it.
            ->renderHook(PanelsRenderHook::BODY_START, fn (): string => filament()->auth()->check() ? '' : view('filament.shell.theme-toggle', ['class' => 'an-login-theme'])->render());
    }

    /** @return array<int, string> */
    public static function gray(): array
    {
        return [
            50 => '#f9f9f7', 100 => '#f1f0ec', 200 => '#e1e0d9', 300 => '#c3c2b7', 400 => '#a3a199',
            500 => '#898781', 600 => '#52514e', 700 => '#383835', 800 => '#2c2c2a', 900 => '#1a1a19', 950 => '#0d0d0d',
        ];
    }

    /** @return array<int, string> */
    public static function primary(): array
    {
        return [
            50 => '#eef5fd', 100 => '#d9e8fa', 200 => '#b6d3f5', 300 => '#86b5ee', 400 => '#3987e5',
            500 => '#3280de', 600 => '#2a78d6', 700 => '#2263b3', 800 => '#1d4f8d', 900 => '#193f6f', 950 => '#10274a',
        ];
    }
}
