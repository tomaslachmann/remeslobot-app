<?php

use App\Domain\Units\Unit;

it('má schválené jednotky a jejich kódy pro doklady', function () {
    $actual = [];
    foreach (Unit::cases() as $unit) {
        $actual[$unit->value] = [$unit->label(), $unit->documentCode()];
    }

    expect($actual)->toBe([
        'metre' => ['m', 'MTR'], 'square_metre' => ['m²', 'MTK'], 'cubic_metre' => ['m³', 'MTQ'],
        'piece' => ['ks', 'H87'], 'package' => ['bal.', 'XPK'], 'hour' => ['h', 'HUR'],
        'day' => ['den', 'DAY'], 'kilogram' => ['kg', 'KGM'], 'tonne' => ['t', 'TNE'],
        'litre' => ['l', 'LTR'], 'lump_sum' => ['paušál', 'LS'], 'kilometre' => ['km', 'KMT'],
        'set' => ['kpl', 'SET'], 'roll' => ['role', 'XRO'],
    ])->and(Unit::tryFrom('bm'))->toBeNull();
});
