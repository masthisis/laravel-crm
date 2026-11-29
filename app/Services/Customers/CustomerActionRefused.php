<?php

namespace App\Services\Customers;

use RuntimeException;

/** A پرونده مشتری action was refused; the code is the HTTP-style reason (403/404/409/422/502/503). */
class CustomerActionRefused extends RuntimeException
{
    public static function forbidden(): self
    {
        return new self('دسترسی لازم برای این کار را ندارید.', 403);
    }
}
