<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\UndoWindow;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Time\DatabaseClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\TickingClock;

/*
 * Jedny hodiny pro odchozí zprávy a rozhodnutí o návrzích (#756 A5, #405): hodiny databáze, stejné jako
 * `created_at` zpráv místnosti. Server aplikace může mít jiný čas než databáze (víc serverů, N10 review #157); zařazení,
 * převzetí, stáří odesílání ani okamžik souhlasu se podle hodin PHP neřídí.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(function () {
    TickingClock::reset();
    Outbound::resetClock();
});

/*
 * Den firmy (`local_date`) i konec okna na vrácení (`dispatch_after`) jsou z jednoho čtení hodin databáze,
 * i když hodiny při každém čtení postoupí o sekundu a během zařazení přejdou půlnoc času firmy. Start se
 * posouvá, ať půlnoc padne na každé čtení. Hodiny PHP stojí o hodinu dřív.
 */
it('local_date a dispatch_after zprávy jsou z jednoho čtení hodin databáze i přes půlnoc', function (int $second) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 23:00');
    $customer = Outbound::customer($a, 'sms');
    $start = CarbonImmutable::parse(sprintf('2026-11-03 23:59:%02d', $second), 'Europe/Prague');
    TickingClock::database($start);

    $result = Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']);
    TickingClock::reset();
    $message = Outbound::queued($a, $result);
    $queuedAt = $message->dispatch_after?->subSeconds(UndoWindow::SECONDS);

    expect($queuedAt?->greaterThan($start))->toBeTrue()
        ->and((string) $message->local_date)->toBe($queuedAt?->setTimezone('Europe/Prague')->format('Y-m-d'));
})->with(range(30, 59));

it('dispečer pozná zralou zprávu podle hodin databáze, i když hodiny PHP jdou napřed nebo pozadu', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));

    Outbound::skewed('2026-11-03 10:00:30', '2026-11-03 10:06');
    Outbound::dispatch();
    $early = Outbound::message($a, $message->id);
    Outbound::skewed('2026-11-03 10:01', '2026-11-03 09:55');
    Outbound::dispatch();

    expect($early->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Sent)->local_date->toBe('2026-11-03')
        ->and(Outbound::sms())->toHaveCount(1);
});

it('zaseknuté odesílání se počítá od převzetí na hodinách databáze, ne podle hodin PHP', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    // Worker se zpožděnými hodinami zprávu převzal a před odesláním padl: zůstane `dispatching`.
    Outbound::skewed('2026-11-03 10:02', '2026-11-03 09:50');
    expect(CompanyActions::run($a, new ClaimMessage($message->id))->data['outcome'] ?? null)->toBe('dispatching');

    Outbound::skewed('2026-11-03 10:05', '2026-11-03 10:20');
    Outbound::dispatch();
    $fresh = Outbound::message($a, $message->id);
    Outbound::skewed('2026-11-03 10:07:01', '2026-11-03 10:00');
    Outbound::dispatch();

    expect($fresh->status)->toBe(OutboundStatus::Dispatching)
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Unknown);
});

it('souhlas „Poslat znovu“ platí od odpovědi na hodinách databáze: co zákazník napsal po něm, pokus zastaví, i když PHP jde napřed', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    Outbound::dispatch('2026-11-04 10:05');
    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('expired');
    $person = (string) Outbound::roomPerson($a, $message->room_id);
    $proposal = Proposals::approval($a, $message->room_id, ['type' => 'resend_message', 'input' => [
        'message_id' => $message->id, 'person_id' => $person, 'reason' => 'expired',
    ]]);
    $tradesman = Proposals::tradesman($a);

    // Hodiny PHP jdou o dvě minuty napřed: zákazník napíše po souhlasu, ale dřív, než ukazují hodiny PHP.
    Outbound::skewed('2026-11-04 10:10', '2026-11-04 10:12');
    expect(Proposals::answer($a, $tradesman, $proposal, ['decision' => 'approve'])->ok())->toBeTrue();
    Outbound::skewed('2026-11-04 10:11', '2026-11-04 10:13');
    Outbound::write($a, ['room' => $message->room_id, 'input' => '', 'person' => $person], 'email');
    Outbound::skewed('2026-11-04 10:13', '2026-11-04 10:15');
    expect(CompanyActions::run($a, new RequeueMessage($message->id, $proposal))->ok())->toBeTrue();
    Outbound::dispatch('2026-11-04 10:15');

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('customer_wrote')->attempt->toBe(2)
        ->and(Outbound::zulu(Outbound::message($a, $message->id)->confirmed_at))->toBe('2026-11-04 09:10');
});

it('hodiny databáze v provozu zastavit nejde', function () {
    app()->instance('env', 'production');

    try {
        expect(fn () => DatabaseClock::freeze(CarbonImmutable::now()))->toThrow(LogicException::class);
    } finally {
        app()->instance('env', 'testing');
    }
    expect(DB::scalar("select coalesce(current_setting('app.clock', true), '')"))->toBe('');
});

it('DatabaseClock::during vrátí hodiny databáze přesně do předchozího stavu, ne podle hodin PHP', function () {
    Outbound::skewed('2026-11-03 10:00', '2026-11-03 10:05');
    $during = DatabaseClock::during(CarbonImmutable::parse('2026-11-03 11:00', 'Europe/Prague'), fn () => app(RoomTimeline::class)->clock());
    $after = app(RoomTimeline::class)->clock();
    DatabaseClock::reset();
    DatabaseClock::during(CarbonImmutable::parse('2026-11-03 11:00', 'Europe/Prague'), fn () => null);

    expect(Outbound::zulu($during))->toBe('2026-11-03 10:00')
        ->and(Outbound::zulu($after))->toBe('2026-11-03 09:00')
        ->and(DB::scalar("select coalesce(current_setting('app.clock', true), '')"))->toBe('');
});
