<?php

use App\Domains\Telemetry\Support\Bucket;

it('puts a count in its bucket', function (int $count, string $bucket) {
    expect(Bucket::of($count))->toBe($bucket);
})->with([
    [0, '0'],
    [1, '1'],
    [2, '2-5'],
    [5, '2-5'],
    [6, '6-10'],
    [10, '6-10'],
    [11, '11-25'],
    [25, '11-25'],
    [26, '26-50'],
    [50, '26-50'],
    [51, '51-100'],
    [100, '51-100'],
    [101, '101-250'],
    [250, '101-250'],
    [251, '251-1000'],
    [1000, '251-1000'],
    [1001, '1000+'],
    [PHP_INT_MAX, '1000+'],
]);
