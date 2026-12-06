<?php

final class FiscalPeriodPostingBlockedException extends RuntimeException
{
    public function __construct(string $message)
    {
        parent::__construct($message, 409);
    }
}
