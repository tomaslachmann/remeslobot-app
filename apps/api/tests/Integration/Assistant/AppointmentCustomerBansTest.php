<?php

use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\CancelForTradesman\CancelForTradesmanCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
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
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Zákazy u zpráv o termínech (#2064 díl 3, review kola 1 B1): zpráva o termínu je Bářina (zakladatel 21. 12. 2026:
 * „Ano, vše Bářino (Doporučeno)“), takže ji drží „mluvím jen já“, zákaz kontaktu i „nikdy nezahajuj“ jako každou její
 * zprávu. Platí už při volání nástroje; zrušení termínu proběhne bez zprávy, jednou definicí s `write_customer` ({@see CustomerBans}): karta ani úkon
 * nevzniknou, termín zůstane, jak byl, nic neodejde a Bára dostane týž důvod jako u `write_customer` (zakladatel
 * 17. 12. 2026: „Nic, řekne Vám to (Doporučeno)“). Kontrola diktátu se nevolá. Přes šev tahu s falešným modelem.
 *
 * | nástroj × zákaz | chování |
 * |---|---|
 * | nabídka / přesun × „mluvím jen já“ / zákaz kontaktu / „nikdy nezahajuj“ | žádná karta, termín beze změny, žádná zpráva, důvod pro Báru |
 * | zrušení × tytéž zákazy (zakladatel 21. 12. 2026: „Zrušit bez zpráv a zeptat se jestli mu má dát vědět, že má zákaz“) | karta jen se zrušením, bez kontroly diktátu; výsledek nese důvod a otázku pro řemeslníka; po schválení termín zrušený, žádná odchozí zpráva |
 * | „nikdy nezahajuj“ jen na zakázce A (#260 b2) × nabídka na zakázce A / B | u A nic nevznikne a Bára dostane důvod, u B nabídka projde kontrolou diktátu |
 */

uses(CleanDatabase::class);

dataset('appointment bans', [
    '„mluvím jen já“' => [fn ($test) => Outbound::silent($test->scene->company, $test->scene->customerId), CustomerBans::SILENT],
    'zákaz kontaktu' => [fn ($test) => expect(CompanyActions::run($test->scene->company, new SetContactRefusal($test->scene->customerId, true))->ok())->toBeTrue(), CustomerBans::REFUSED],
    '„nikdy nezahajuj“' => [fn ($test) => Rules::agree($test->scene->company, 'never_initiate', 'person', $test->scene->customerId, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']), CustomerBans::NEVER],
]);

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
 * je jen s `$checked`, jinak by ji tah nedostal. Vrátí první odstavec výsledku nástroje, jestli je to chyba, a počet volání modelu.
 *
 * @param  array<string, mixed>  $input
 * @return array{0: string, 1: bool, 2: int}
 */
function bansTurn(mixed $test, string $tool, array $input, bool $checked = false): array
{
    $call = fn () => Reply::withToolCall($tool, ['said' => 'napiš jí to', 'claims' => TradesmanTurns::saidClaims($test->scene), ...$input], id: 'call_ban');
    $model = TradesmanTurns::ask($test->scene, 'Zařiď to a napiš jí to.', [$call, ...($checked ? [ReplyTurns::checkPasses()] : []), Reply::withText('Napiš jí to prosím sám.')]);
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

it('zákaz u nabídky a přesunu: karta ani úkon nevzniknou, termín zůstane a Bára dostane týž důvod jako u write_customer', function (string $tool, Closure $input, string $prefix, Closure $ban, string $reason) {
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
])->with('appointment bans');

it('zákaz u zrušení termínu: karta jen zruší, zpráva nevznikne a Bára dostane důvod i otázku pro řemeslníka; po schválení je termín zrušený a nic neodešlo', function (Closure $ban, string $reason) {
    $ban($this);

    [$result, $error, $calls] = bansTurn($this, CancelAppointmentTool::NAME, ['appointment_id' => $this->agreedId, 'text' => 'Pan Hájek {time:1} bohužel nestihne, termín ruší.']);
    $card = CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->sole());

    expect([$result, $error])->toBe([CancelAppointmentTool::READY_SILENT.' '.sprintf(CancelAppointmentTool::SILENT, $reason), false])
        // Volání modelu: tah a odpověď po výsledku, kontrola diktátu ne (zpráva není).
        ->and($calls)->toBe(2)
        ->and($card->payload['command']['type'])->toBe(CancelForTradesmanCommand::NAME)
        ->and(bansAppointments($this)[0][0])->toBe(AppointmentState::Agreed->value);

    Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve']);
    HoldTurns::consumers();
    Turns::drainEvents();

    expect(Proposals::load($this->scene->company, $card->id)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(bansAppointments($this)[0][0])->toBe(AppointmentState::Cancelled->value)
        ->and(bansCardsAndSent($this)[1])->toBe(0);
})->with('appointment bans');

it('„nikdy nezahajuj“ na jedné zakázce drží zprávu o termínu té zakázky, jiné zakázky téhož zákazníka ne', function (bool $banned) {
    $other = Jobs::create($this->scene->company, $this->scene->customerId, 'Kuchyň Nováková');
    BlindFake::knows($other, 'druhá zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
    Rules::agree($this->scene->company, 'never_initiate', 'job', $this->scene->jobId, Rules::COMPOSED, ['forbids' => true]);
    $input = ['job_id' => $banned ? $this->scene->jobId : $other, 'kind' => 'survey', 'parts' => [['date' => '2026-11-12', 'from_time' => '09:00', 'to_time' => null]], 'text' => 'Pan Hájek by mohl přijet na zaměření {time:1}. Hodilo by se vám to?'];

    [$result, $error, $calls] = bansTurn($this, OfferAppointmentTool::NAME, $input, checked: ! $banned);

    expect($banned ? [$result, $error, $calls] : [$error, $calls])->toBe($banned ? [OfferAppointmentTool::NOT_RAISED.CustomerBans::NEVER, true, 2] : [false, 3])
        // Karta, nebo rovnou podržený čas na jiné zakázce: u zákazu ani jedno.
        ->and(bansCardsAndSent($this)[0] + CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->where('job_id', $other)->count()) > 0)->toBe(! $banned);
})->with(['nabídka na zakázce se zákazem' => [true], 'nabídka na jiné zakázce' => [false]]);
