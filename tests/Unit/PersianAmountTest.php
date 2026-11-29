<?php

use App\Support\Persian;

/** Legacy totals are free text: grouping commas, decimals, a leading space, negatives (wallet > price). */
it('reads legacy amount text as whole toman', function (?string $text, int $amount) {
    expect(Persian::toInt($text))->toBe($amount);
})->with([
    ['2500000', 2500000],
    ['۲,۵۰۰,۰۰۰', 2500000],
    ['1,200,000', 1200000],
    [' 140000000', 140000000],
    ['8123508.9', 8123509],          // a decimal point is not a digit (it read as 81235089)
    ['4099.9999999995', 4100],       // it read as 40999999999995 and broke the import
    ['-140000000', 0],               // wallet covered more than the price: nothing paid
    ['.', 0],
    [null, 0],
]);
