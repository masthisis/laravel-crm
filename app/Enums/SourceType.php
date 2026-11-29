<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum SourceType: string implements HasLabel
{
    case FormEmbed = 'form_embed';
    case Webhook = 'webhook';
    case Api = 'api';
    case DatabaseSync = 'database_sync';
    case Import = 'import';
    case Manual = 'manual';

    public function getLabel(): string
    {
        return match ($this) {
            self::FormEmbed => 'فرم تعبیه‌شده',
            self::Webhook => 'وب‌هوک / API',
            self::Api => 'API',
            self::DatabaseSync => 'همگام‌سازی پایگاه‌داده بیرونی',
            self::Import => 'درون‌ریزی CSV',
            self::Manual => 'ثبت دستی',
        };
    }
}
