<?php

namespace App\Store;

final class StoreBusyException extends \DomainException
{
    public const USER_MESSAGE = 'The Store is busy. Nothing was saved. Try again in a moment.';

    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct(self::USER_MESSAGE, 409, $previous);
    }
}
