<?php

namespace App\Domains\Telemetry\Support;

class Bucket
{
    public const array ALL = ['0', '1', '2-5', '6-10', '11-25', '26-50', '51-100', '101-250', '251-1000', '1000+'];

    public static function of(int $n): string
    {
        return match (true) {
            $n <= 0 => '0',
            $n === 1 => '1',
            $n <= 5 => '2-5',
            $n <= 10 => '6-10',
            $n <= 25 => '11-25',
            $n <= 50 => '26-50',
            $n <= 100 => '51-100',
            $n <= 250 => '101-250',
            $n <= 1000 => '251-1000',
            default => '1000+',
        };
    }
}
