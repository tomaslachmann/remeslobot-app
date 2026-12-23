<?php

use App\Domain\Appointments\Booking\FreeWindow;
use App\Domain\Assistant\Script\ScriptSlot;
use App\Domain\Calendar\AppointmentKind;
use App\Support\Time\SignedTimeRangeId;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/*
 * Identifikátor času s otiskem firmy a člena (#711, review #728). `id` volných časů na čekajících
 * kartách musí platit i po změně kódu, proto tvar `ScriptSlot` hlídá doslovná hodnota.
 */

const SIGNED_COMPANY = '0190a0a0-0000-7000-8000-00000000000a';

const SIGNED_WORKER = '0190a0a0-0000-7000-8000-00000000000b';

function signedRange(): TimeRange
{
    return new TimeRange(CarbonImmutable::createFromTimestampUTC(1778572800), CarbonImmutable::createFromTimestampUTC(1778576400));
}

it('id volného času ze scénáře má dál stejný tvar, jaký nesou čekající karty', function () {
    $expected = 'survey:1778572800:1778576400:'.hash('sha256', SIGNED_COMPANY.'|'.SIGNED_WORKER.'|1778572800|1778576400');
    $slot = new ScriptSlot(SIGNED_COMPANY, SIGNED_WORKER, signedRange(), Timezone::fromName('Europe/Prague'));

    expect($slot->id)->toBe($expected)
        ->and(ScriptSlot::fromId($expected, SIGNED_COMPANY, SIGNED_WORKER, Timezone::fromName('Europe/Prague'))?->during)->toEqual(signedRange());
});

it('id volného času ze scénáře nese otisk cesty; upravený otisk a cizí značka se nepřečtou', function () {
    $timezone = Timezone::fromName('Europe/Prague');
    $read = fn (string $id): ?ScriptSlot => ScriptSlot::fromId($id, SIGNED_COMPANY, SIGNED_WORKER, $timezone);
    $slot = new ScriptSlot(SIGNED_COMPANY, SIGNED_WORKER, signedRange(), $timezone, '0123456789abcdef');

    expect($read($slot->id)?->basis)->toBe('0123456789abcdef')
        ->and($read($slot->id)?->during)->toEqual(signedRange())
        ->and($read($slot->id)?->id)->toBe($slot->id)
        ->and($read(new ScriptSlot(SIGNED_COMPANY, SIGNED_WORKER, signedRange(), $timezone)->id)?->basis)->toBeNull()
        ->and($read(str_replace('0123456789abcdef', '0123456789abcdee', $slot->id)))->toBeNull()
        ->and($read(str_replace(':travel-0123456789abcdef', '', $slot->id)))->toBeNull()
        ->and($read(SignedTimeRangeId::of('survey', SIGNED_COMPANY, SIGNED_WORKER, signedRange(), label: 'work-0123456789abcdef')))->toBeNull();
});

it('okno nese délku času a bez délky se vrátí bez ní', function (?int $minutes) {
    $window = new FreeWindow(SIGNED_COMPANY, SIGNED_WORKER, AppointmentKind::Survey, signedRange(), $minutes);
    $read = FreeWindow::fromId($window->id, SIGNED_COMPANY, SIGNED_WORKER);

    expect($read?->minutes)->toBe($minutes)
        ->and($read?->during)->toEqual(signedRange());
})->with(['zaměření' => [60], 'práce' => [null]]);

it('okno nese druh termínu nezávisle na délce a upravený druh se nepřečte', function (AppointmentKind $kind, ?int $minutes, AppointmentKind $other) {
    $window = new FreeWindow(SIGNED_COMPANY, SIGNED_WORKER, $kind, signedRange(), $minutes);

    expect(FreeWindow::fromId($window->id, SIGNED_COMPANY, SIGNED_WORKER)?->kind)->toBe($kind)
        ->and(FreeWindow::fromId(str_replace(":{$kind->value}:", ":{$other->value}:", $window->id), SIGNED_COMPANY, SIGNED_WORKER))->toBeNull();
})->with([
    'práce s délkou' => [AppointmentKind::Work, 60, AppointmentKind::Survey],
    'zaměření bez délky' => [AppointmentKind::Survey, null, AppointmentKind::Work],
]);

it('cizí, upravené ani jinak označené id se nepřečte', function (Closure $tamper, string $company, string $worker) {
    $id = SignedTimeRangeId::of('window', SIGNED_COMPANY, SIGNED_WORKER, signedRange(), 60);

    expect(SignedTimeRangeId::read($tamper($id), 'window', $company, $worker, withNumber: true))->toBeNull();
})->with([
    'jiná firma' => [fn (string $id) => $id, '0190a0a0-0000-7000-8000-00000000000c', SIGNED_WORKER],
    'jiný člen' => [fn (string $id) => $id, SIGNED_COMPANY, '0190a0a0-0000-7000-8000-00000000000c'],
    'upravený čas' => [fn (string $id) => str_replace(':1778572800:', ':1778572801:', $id), SIGNED_COMPANY, SIGNED_WORKER],
    'upravené číslo' => [fn (string $id) => str_replace(':60:', ':61:', $id), SIGNED_COMPANY, SIGNED_WORKER],
    'jiný tvar' => [fn (string $id) => substr($id, 0, 40), SIGNED_COMPANY, SIGNED_WORKER],
    'konec před začátkem' => [fn (string $id) => str_replace(':1778572800:1778576400:', ':1778576400:1778572800:', $id), SIGNED_COMPANY, SIGNED_WORKER],
]);

it('id se začátkem rovným konci se nepřečte, ani se správným otiskem', function () {
    $id = 'window:1778572800:1778572800:60:'.hash('sha256', SIGNED_COMPANY.'|'.SIGNED_WORKER.'|1778572800|1778572800|60');

    expect(SignedTimeRangeId::read($id, 'window', SIGNED_COMPANY, SIGNED_WORKER, withNumber: true))->toBeNull();
});
