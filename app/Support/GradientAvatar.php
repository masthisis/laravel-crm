<?php

namespace App\Support;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Illuminate\Database\Eloquent\Model;

/**
 * The analytics avatar (blue→violet gradient with the name's first letter) as an inline SVG, so no
 * request leaves for an external avatar service.
 */
class GradientAvatar implements AvatarProvider
{
    public function get(Model $record): string
    {
        $initial = e(mb_substr(trim((string) filament()->getUserName($record)), 0, 1) ?: '?');

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 36 36">'
            .'<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#3987e5"/><stop offset="1" stop-color="#9085e9"/></linearGradient></defs>'
            .'<rect width="36" height="36" fill="url(#g)"/>'
            .'<text x="18" y="18" dy=".35em" text-anchor="middle" font-family="Vazirmatn, sans-serif" font-size="15" font-weight="600" fill="#fff">'.$initial.'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
