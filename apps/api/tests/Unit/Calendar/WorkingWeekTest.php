<?php

use App\Domain\Calendar\InvalidCalendarSettings;
use App\Domain\Calendar\WorkingWeek;
use App\Support\Time\Timezone;

/*
 * Týden pracovní doby (#1644): spojování dnů v textu, přepsání dnů a důvod odmítnutí.
 */

beforeEach(fn () => $this->timezone = Timezone::fromName('Europe/Prague'));

it('text spojí po sobě jdoucí dny se stejnou dobou a ukáže úseky dne', function () {
    $week = WorkingWeek::of($this->timezone, [1 => [['07:00', '16:00']], 2 => [['07:00', '16:00']], 3 => [['07:00', '16:00']], 5 => [['07:00', '12:00'], ['13:00', '15:00']], 6 => [['07:00', '12:00'], ['13:00', '15:00']], 7 => []]);

    expect($week->text())->toBe('po–st 07:00–16:00, pá–so 07:00–12:00 a 13:00–15:00');
});

it('týden bez dne se jmenuje „nic“ a je prázdný', function () {
    expect(WorkingWeek::of($this->timezone, [3 => []])->text())->toBe('nic')
        ->and(WorkingWeek::of($this->timezone, [])->isEmpty())->toBeTrue();
});

it('with přepíše jen poslané dny a prázdný seznam den zruší', function () {
    $week = WorkingWeek::of($this->timezone, [1 => [['07:00', '16:00']], 2 => [['07:00', '16:00']]]);

    expect($week->with($this->timezone, [2 => [['07:00', '12:00']], 1 => []])->toArray())->toBe([2 => [['07:00', '12:00']]]);
});

it('neplatný týden se odmítne s důvodem', function (array $week, string $reason) {
    expect(fn () => WorkingWeek::of($this->timezone, $week))->toThrow(InvalidCalendarSettings::class, $reason);
})->with([
    'konec před začátkem' => [[1 => [['16:00', '07:00']]], 'Neplatný úsek pracovní doby 16:00–07:00.'],
    'překryv' => [[1 => [['07:00', '12:00'], ['11:00', '16:00']]], 'překrývají'],
    'den mimo týden' => [[9 => [['07:00', '16:00']]], 'Neplatný den v týdnu: 9.'],
]);
