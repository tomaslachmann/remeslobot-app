<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\UndoWindow;
use Carbon\CarbonImmutable;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\TickingClock;

/*
 * Jedno čtení hodin na zařazení odchozí zprávy (#756 A5, #405): den firmy (`local_date`) i konec okna
 * na vrácení (`dispatch_after`) jsou z téhož okamžiku, i když hodiny při každém čtení postoupí o sekundu
 * a během zařazení přejdou půlnoc času firmy. Start zařazení se posouvá, ať půlnoc padne na každé čtení.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => TickingClock::reset());

it('local_date a dispatch_after zprávy jsou z jednoho čtení hodin i přes půlnoc', function (int $second) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 23:00');
    $customer = Outbound::customer($a, 'sms');
    $start = CarbonImmutable::parse(sprintf('2026-11-03 23:59:%02d', $second), 'Europe/Prague');
    TickingClock::mutable($start);
    TickingClock::immutable($start);

    $result = Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']);
    TickingClock::reset();
    $message = Outbound::queued($a, $result);

    expect((string) $message->local_date)->toBe($message->dispatch_after?->subSeconds(UndoWindow::SECONDS)->setTimezone('Europe/Prague')->format('Y-m-d'));
})->with(range(30, 59));
