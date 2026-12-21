<?php

use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CancelAppointment\CancellableAppointment;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationCheck;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Rules;

/*
 * Zákazy u zpráv o termínech (#2064 díl 3, review kola 1 B1): zpráva o termínu je Bářina (zakladatel 21. 12. 2026:
 * „Ano, vše Bářino (Doporučeno)“), takže ji drží „mluvím jen já“, zákaz kontaktu i „nikdy nezahajuj“ jako každou její
 * zprávu. Platí už při volání nástroje, jednou definicí s `write_customer` ({@see CustomerBans}): karta ani úkon
 * nevzniknou, termín zůstane, jak byl, nic neodejde a Bára dostane týž důvod jako u `write_customer` (zakladatel
 * 17. 12. 2026: „Nic, řekne Vám to (Doporučeno)“). Kontrola diktátu se nevolá. Přes šev tahu s falešným modelem.
 *
 * | nástroj × zákaz | chování |
 * |---|---|
 * | nabídka / přesun / zrušení × „mluvím jen já“ / zákaz kontaktu / „nikdy nezahajuj“ | žádná karta, termín beze změny, žádná zpráva, důvod pro Báru |
 * | tři odmítnutí zákazem (nabídka / přesun / zrušení) u dvou zákazníků, pak platné zrušení u třetího | odmítnutí pokus ze společného stropu nespotřebují (#2051), karta vznikne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->agreedId = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($this->agreedId, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');
    BlindFake::knows($this->scene->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
});

afterEach(fn () => Turns::repairInserts());

/**
 * Tah řemeslníka, ve kterém Bára zavolá `$tool` se vstupem `$input` a pak odpoví; kontrola diktátu v scénáři modelu
 * není, takže by ji tah nedostal. Vrátí první odstavec výsledku nástroje, jestli je to chyba, a počet volání modelu.
 *
 * @param  array<string, mixed>  $input
 * @return array{0: string, 1: bool, 2: int}
 */
function bansTurn(mixed $test, string $tool, array $input): array
{
    $call = fn () => Reply::withToolCall($tool, ['said' => 'napiš jí to', 'claims' => TradesmanTurns::saidClaims($test->scene), ...$input], id: 'call_ban');
    $model = TradesmanTurns::ask($test->scene, 'Zařiď to a napiš jí to.', [$call, Reply::withText('Napiš jí to prosím sám.')]);
    [[$result, $error]] = ReplyTurns::results($model);
    Turns::drainEvents();

    return [explode("\n\n", $result)[0], $error, count($model->prompts())];
}

/**
 * Termíny zakázky scény jako stav, verze a začátek.
 *
 * @return list<array{string, int, string}>
 */
function bansAppointments(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => Appointment::query()->where('job_id', $test->scene->jobId)->orderBy('id')->get()
        ->map(fn (Appointment $appointment) => [$appointment->state->value, (int) $appointment->version, $appointment->startsAt()->toIso8601String()])->all());
}

/** Karty schválení a odchozí zprávy firmy scény. */
function bansCardsAndSent(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => [
        Proposal::query()->where('type', 'approval')->count(),
        RoomMessage::query()->where('direction', MessageDirection::Outbound)->count(),
    ]);
}

it('zákaz u zprávy o termínu: karta ani úkon nevzniknou, termín zůstane a Bára dostane týž důvod jako u write_customer', function (string $tool, Closure $input, string $prefix, Closure $ban, string $reason) {
    $before = bansAppointments($this);
    $ban($this);

    [$result, $error, $calls] = bansTurn($this, $tool, $input($this));

    expect([$result, $error])->toBe([$prefix.$reason, true])
        // Volání modelu: tah a odpověď po výsledku, kontrola diktátu ne.
        ->and($calls)->toBe(2)
        ->and(bansAppointments($this))->toBe($before)
        ->and($before)->toBe([[AppointmentState::Agreed->value, $before[0][1], Appointments::at('2026-11-11 09:00')->utc()->toIso8601String()]])
        ->and(bansCardsAndSent($this))->toBe([0, 0]);
})->with([
    'nabídka' => [OfferAppointmentTool::NAME, fn ($test) => ['job_id' => $test->scene->jobId, 'kind' => 'survey', 'parts' => [['date' => '2026-11-12', 'from_time' => '09:00', 'to_time' => null]], 'text' => 'Pan Hájek by mohl přijet na zaměření {time:1}. Hodilo by se vám to?'], OfferAppointmentTool::NOT_RAISED],
    'přesun' => [RescheduleAppointmentTool::NAME, fn ($test) => ['appointment_id' => $test->agreedId, 'parts' => [['date' => '2026-11-12', 'from_time' => '10:00', 'to_time' => null]], 'text' => 'Pan Hájek potřebuje termín přesunout. Hodilo by se vám {time:1}?'], OfferAppointmentTool::NOT_RAISED],
    'zrušení' => [CancelAppointmentTool::NAME, fn ($test) => ['appointment_id' => $test->agreedId, 'text' => 'Pan Hájek {time:1} bohužel nestihne, termín ruší.'], CancellableAppointment::NOT_CANCELLED],
])->with([
    '„mluvím jen já“' => [fn ($test) => Outbound::silent($test->scene->company, $test->scene->customerId), CustomerBans::SILENT],
    'zákaz kontaktu' => [fn ($test) => expect(CompanyActions::run($test->scene->company, new SetContactRefusal($test->scene->customerId, true))->ok())->toBeTrue(), CustomerBans::REFUSED],
    '„nikdy nezahajuj“' => [fn ($test) => Rules::agree($test->scene->company, 'never_initiate', 'person', $test->scene->customerId, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']), CustomerBans::NEVER],
]);

it('odmítnutí zákazem pokus ze společného stropu nespotřebují: po třech u dvou zákazníků platné zrušení u třetího kartu založí (#2051)', function (string $tool, Closure $input, string $prefix) {
    expect(CompanyActions::run($this->scene->company, new SetContactRefusal($this->scene->customerId, true))->ok())->toBeTrue();
    $silent = $this->scene->otherCustomer('602333444');
    $silentId = $silent->agreed(Appointments::slot('2026-11-12 09:00'));
    Outbound::silent($silent->company, $silent->customerId);
    $other = $this->scene->otherCustomer();
    $otherId = $other->agreed(Appointments::slot('2026-11-13 09:00'));
    Turns::drainEvents();
    BlindFake::knows($silentId, 'termín druhého zákazníka z přípravy testu');
    BlindFake::knows($silent->jobId, 'zakázka druhého zákazníka z přípravy testu');
    BlindFake::knows($otherId, 'termín třetího zákazníka z přípravy testu');
    $call = fn (string $name, string $id, array $in) => fn () => Reply::withToolCall($name, ['said' => 'napiš jim to', 'claims' => TradesmanTurns::saidClaims($this->scene), ...$in], id: $id);
    $refused = fn (string $id, Appointments $of, string $appointment) => $call($tool, $id, $input($of, $appointment));
    $model = TradesmanTurns::ask($this->scene, 'Zařiď to a napiš jim to.', [
        $refused('call_1', $this->scene, $this->agreedId),
        $refused('call_2', $silent, $silentId),
        $refused('call_3', $this->scene, $this->agreedId),
        $call(CancelAppointmentTool::NAME, 'call_4', ['appointment_id' => $otherId, 'text' => 'Pan Hájek {time:1} bohužel nestihne, termín ruší.']),
        ReplyTurns::checkPasses(),
        Reply::withText('Dvěma to nejde, třetímu je to nachystané.'),
    ]);
    $results = ReplyTurns::results($model);
    Turns::drainEvents();

    expect(array_map(fn (array $result) => explode("\n\n", $result[0])[0], array_slice($results, 0, 3)))
        ->toBe([$prefix.CustomerBans::REFUSED, $prefix.CustomerBans::SILENT, $prefix.CustomerBans::REFUSED])
        ->and($results[3][1])->toBeFalse()
        ->and($results[3][0])->toStartWith(CancelAppointmentTool::READY)->not->toContain(DictationCheck::GAVE_UP)
        ->and(bansCardsAndSent($this))->toBe([1, 0]);
})->with([
    'zrušení' => [CancelAppointmentTool::NAME, fn (Appointments $of, string $appointment) => ['appointment_id' => $appointment, 'text' => 'Pan Hájek {time:1} bohužel nestihne, termín ruší.'], CancellableAppointment::NOT_CANCELLED],
    'přesun' => [RescheduleAppointmentTool::NAME, fn (Appointments $of, string $appointment) => ['appointment_id' => $appointment, 'parts' => [['date' => '2026-11-12', 'from_time' => '14:00', 'to_time' => null]], 'text' => 'Pan Hájek potřebuje termín přesunout. Hodilo by se vám {time:1}?'], OfferAppointmentTool::NOT_RAISED],
    'nabídka' => [OfferAppointmentTool::NAME, fn (Appointments $of) => ['job_id' => $of->jobId, 'kind' => 'survey', 'parts' => [['date' => '2026-11-12', 'from_time' => '13:00', 'to_time' => null]], 'text' => 'Pan Hájek by mohl přijet na zaměření {time:1}. Hodilo by se vám to?'], OfferAppointmentTool::NOT_RAISED],
]);
