<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum IntegrationDriver: string implements HasLabel
{
    case Webhook = 'webhook';
    case FormEmbed = 'form_embed';
    case DatabaseSync = 'database_sync';
    case Manual = 'manual';

    public function getLabel(): string
    {
        return match ($this) {
            self::Webhook => 'وب‌هوک (POST /api/leads)',
            self::FormEmbed => 'فرم تعبیه‌شده',
            self::DatabaseSync => 'همگام‌سازی پایگاه‌داده بیرونی',
            self::Manual => 'دستی',
        };
    }
}
