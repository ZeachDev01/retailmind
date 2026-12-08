<?php

namespace App\Support;

final class Gtin
{
    public static function isValid(string $code): bool
    {
        if (!preg_match('/^(?:[0-9]{8}|[0-9]{12,14})$/D', $code) || trim($code, '0') === '') return false;

        $sum = 0;
        foreach (str_split(strrev($code)) as $index => $digit) {
            $sum += (int)$digit * ($index % 2 === 0 ? 1 : 3);
        }
        return $sum % 10 === 0;
    }

    public static function upcAlternate(string $code): string
    {
        if (!self::isValid($code)) return $code;

        if (strlen($code) === 12) return '0' . $code;
        if (strlen($code) === 13 && $code[0] === '0') return substr($code, 1);

        return $code;
    }
}
