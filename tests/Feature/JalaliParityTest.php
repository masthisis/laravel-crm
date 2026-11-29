<?php

use App\Support\Jalali;

/**
 * public/js/jalali-picker.js converts dates with a line-for-line port of App\Support\Jalali. The fixture holds 3,000 dates
 * (1300-1500, every year's boundaries incl. leap-year 12/30) converted by that JS in headless Chromium; PHP must agree.
 */
it('agrees with the browser picker on 3,000 Jalali dates', function () {
    $rows = json_decode(file_get_contents(base_path('tests/Fixtures/jalali-parity.json')), true)['rows'];

    expect(count($rows))->toBeGreaterThanOrEqual(3000)
        ->and(collect($rows)->where(7, 1)->count())->toBeGreaterThan(500); // leap years are covered

    foreach ($rows as [$jy, $jm, $jd, $gy, $gm, $gd, $roundTrip, $leap, $days]) {
        expect(Jalali::toGregorian($jy, $jm, $jd))->toBe([$gy, $gm, $gd], "j2g $jy/$jm/$jd")
            ->and(Jalali::toJalali($gy, $gm, $gd))->toBe([$jy, $jm, $jd], "g2j $gy-$gm-$gd")
            ->and($roundTrip)->toBe(1)
            ->and(Jalali::isLeap($jy))->toBe($leap === 1, "leap $jy")
            ->and(Jalali::daysInMonth($jy, $jm))->toBe($days, "dim $jy/$jm");
    }
});
