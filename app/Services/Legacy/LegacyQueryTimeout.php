<?php

namespace App\Services\Legacy;

use RuntimeException;

/**
 * A legacy statement ran past max_statement_time (spec 07 §2: 503
 * QUERY_TIMEOUT). Callers must never read this as "no rows": a job does
 * not advance its cursor, a page shows "retry".
 */
class LegacyQueryTimeout extends RuntimeException
{
    public static function make(\Throwable $previous): self
    {
        return new self('پاسخ سامانه قدیمی طول کشید؛ دوباره تلاش کنید', 503, $previous);
    }

    /** The legacy server could not be reached: same handling as a timeout (retry, never "no rows"). */
    public static function unreachable(\Throwable $previous): self
    {
        return new self('سامانه قدیمی در دسترس نیست؛ کمی بعد دوباره تلاش کنید', 503, $previous);
    }
}
