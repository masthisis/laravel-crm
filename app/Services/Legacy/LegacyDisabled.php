<?php

namespace App\Services\Legacy;

use RuntimeException;

/** The legacy connection is switched off (LEGACY_DB_ENABLED=false). */
class LegacyDisabled extends RuntimeException
{
    public static function make(): self
    {
        return new self('اتصال سامانه قدیمی غیرفعال است (LEGACY_DB_ENABLED=true و LEGACY_DB_* را تنظیم کنید)');
    }
}
