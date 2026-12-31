<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Commands\OfferedTimeMessage\OfferedTimeMessages;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Rooms;

/*
 * Termín z věty řemeslníka nabídnutý zákazníkovi (#1599, story #1597 UC-2a, cesta „zeptej se ho“): Bára založí kartu se
 * zprávou nástrojem `offer_appointment`; po schválení řetěz podrží čas za řemeslníka a pošle zprávu, na zákazníkovo
 * „ano“ je termín domluvený. Kdo, kdy, druh, znění a že se má zeptat, pozná model (tady fake); kód hlídá jeho slova,
 * zakázku, tvar času, obsazenost, dosažitelnost zákazníka a čas ve zprávě. Přes šev: tah řemeslníka s fake modelem,
 * schválení karty a konzumenti událostí. Scéna: Po–Pá 8–16, zaměření na hodinu; „teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    // I hodiny databáze: podle nich zpráva po souhlasu čeká na dobu zpráv a test by jinak závisel na skutečné hodině.
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    BlindFake::knows($this->scene->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
});

const OFFER_DRAFT = 'Hodilo by se vám zaměření {time:1}?';

/** Věta, kterou kód připojí za schválený text: běžná lhůta z pondělí 10:00 je úterý 12:00 (#231). */
const OFFER_DEADLINE = 'Termín prosím potvrďte nejpozději v úterý 10. listopadu ve 12:00.';

const OFFER_INSTRUCTION = 'Dej Horákové středu v 9 na zaměření, zeptej se jí.';

/** Středa 11. 11. 2026 9:00, jak ji řekne člověk. */
function askedTime(): string
{
    return SpokenTime::on(Appointments::at('2026-11-11 09:00'), Timezone::fromName(Appointments::TIMEZONE));
}

/**
 * Řemeslník napíše `$text`, Bára zavolá `offer_appointment` a krátce odpoví; `$checked` = kontrola proti jeho slovům
 * proběhne a projde, s odpovědí kontroly ji proběhne s ní. Vrátí první řádek výsledku nástroje a jestli je to chyba.
 *
 * @param  array<string, mixed>  $input  změny vstupu volání
 * @return array{0: string, 1: bool}
 */
function askedTurn(mixed $test, array $input = [], bool|Reply $checked = true, string $text = OFFER_INSTRUCTION, ?FakeModel &$model = null): array
{
    $call = fn () => Reply::withToolCall(OfferAppointmentTool::NAME, [
        'said' => 'zeptej se jí', 'job_id' => $test->scene->jobId, 'kind' => 'survey',
        'parts' => [['date' => '2026-11-11', 'from_time' => '09:00', 'to_time' => null]],
        'text' => OFFER_DRAFT, ...$input,
    ], id: 'call_offer');
    $check = $checked === true ? ReplyTurns::checkPasses() : $checked;
    $model = TradesmanTurns::ask($test->scene, $text, [$call, ...($check instanceof Reply ? [$check] : []), Reply::withText('Máš to na kartě.')]);
    [[$result, $error]] = ReplyTurns::results($model);
    Turns::drainEvents();

    return [explode("\n\n", $result)[0], $error];
}

/** @return list<Proposal> karty schválení firmy */
function askedCards(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->orderBy('created_at')->get()->all());
}

/** @return list<array{0: AppointmentState, 1: string}> termíny zakázky scény: stav a začátek */
function askedAppointments(mixed $test, ?string $jobId = null): array
{
    return CompanyContext::run($test->scene->company->id, fn () => Appointment::query()->where('job_id', $jobId ?? $test->scene->jobId)->orderBy('created_at')->get()
        ->map(fn (Appointment $appointment) => [$appointment->state, $appointment->startsAt()->setTimezone(Appointments::TIMEZONE)->toIso8601String()])->all());
}

/** @return list<RoomMessage> odchozí zprávy firmy */
function askedOutbound(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->orderBy('created_at')->get()->all());
}

/**
 * Karty čekající na řemeslníka ve složce místnosti, podle ID karty.
 *
 * @return array<string, array<string, mixed>>
 */
function askedWaiting(mixed $test, string $room): array
{
    return array_column(Dossiers::of($test->scene->company, CueSubject::ROOM, $room)['open_items']['waiting_for_tradesman'], null, 'id');
}

/** Řemeslník kartu schválí ťuknutím a exekutor ji provede. */
function askedApprove(mixed $test, bool $later = false): Proposal
{
    $card = askedCards($test)[0];
    Proposals::answer($test->scene->company, $test->scene->workerId, $card->id, SendAt::chosen($test->scene->company, $card->id, $later));
    HoldTurns::consumers();
    Turns::drainEvents();

    return Proposals::load($test->scene->company, $card->id);
}

it('„dej Horákové středu v 9, zeptej se jí“: karta se zněním a časem, bez souhlasu nic neodešlo a čas nikdo nedrží', function () {
    [$result, $error] = askedTurn($this);
    $cards = askedCards($this);
    $message = 'Hodilo by se vám zaměření '.askedTime().'?';

    expect([$result, $error])->toBe([OfferAppointmentTool::READY, false])
        ->and(askedTime())->toContain('11. listopadu v 9:00')
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->subject_id)->toBe(HoldTurns::room($this->scene))
        ->and($cards[0]->payload['text'])->toContain(askedTime())->not->toContain($message)->toContain('Ke zprávě doplním, dokdy termín potvrdit.')
        ->and($cards[0]->payload['command']['input']['steps'][1]['input']['text'])->toBe($message)
        ->and($cards[0]->payload['command']['type'])->toBe('chain')
        ->and(array_column($cards[0]->payload['command']['input']['steps'], 'type'))->toBe(['hold_for_customer', 'offered_time_message'])
        ->and(askedAppointments($this))->toBe([])
        ->and(askedOutbound($this))->toBe([]);
});

it('čekající karta nese ve složce místnosti znění zprávy jako data (message_if_approved), věta nad kartou ho neopakuje; oznámení ani cizí firma ho nemají (#1978)', function () {
    askedTurn($this);
    $card = askedCards($this)[0];
    $room = HoldTurns::room($this->scene);
    $notice = Proposals::id(Proposals::raise($this->scene->company, 'notice', ['text' => 'Ptá se na cenu.'], $room));
    $foreign = Appointments::scene(phone: '777999888');
    Proposals::raise($foreign->company, 'notice', ['text' => 'Jiná firma.'], $foreignRoom = Dossiers::room($foreign->company, $foreign->customerId));
    $waiting = askedWaiting($this, $room);
    $message = 'Hodilo by se vám zaměření '.askedTime().'?';
    $foreignDossier = json_encode(Dossiers::of($foreign->company, CueSubject::ROOM, $foreignRoom), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    expect($waiting[$card->id]['message_if_approved'])->toBe($message)
        ->and($waiting[$card->id])->not->toHaveKey('message_if_approved_truncated')
        ->and($waiting[$card->id]['text'])->toBe($card->payload['text'])->not->toContain('Hodilo by se vám')
        ->and($waiting[$notice])->not->toHaveKey('message_if_approved')
        ->and($foreignDossier)->toContain('Jiná firma.')->not->toContain($message)->not->toContain($card->id);
});

it('poškozený krok v uloženém řetězu složku neshodí: znění dá první čitelný krok se zprávou (#1978)', function () {
    askedTurn($this);
    $card = askedCards($this)[0];
    $payload = $card->payload;
    $payload['command']['input']['steps'][0] = 'poškozený krok';
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card->id)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);

    expect(askedWaiting($this, HoldTurns::room($this->scene))[$card->id]['message_if_approved'])->toBe('Hodilo by se vám zaměření '.askedTime().'?');
});

it('po schválení se čas podrží za řemeslníka (čeká na zákazníka) a odejde zpráva s tím časem jako jeho zpráva', function () {
    askedTurn($this);

    $card = askedApprove($this);
    $sent = askedOutbound($this);

    expect($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and(askedAppointments($this))->toBe([[AppointmentState::AwaitingCustomer, '2026-11-11T09:00:00+01:00']])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->room_id)->toBe(HoldTurns::room($this->scene))
        ->and($sent[0]->body)->toBe('Hodilo by se vám zaměření '.askedTime()."?\n".OFFER_DEADLINE)
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Tradesman)
        ->and($sent[0]->approved_by)->toBe($this->scene->workerId);
});

it('lhůta ve zprávě je ta, kterou termín dostal podržením, ne ta z doby, kdy vznikla karta', function () {
    askedTurn($this, ['parts' => [['date' => '2026-11-13', 'from_time' => '09:00', 'to_time' => null]]]);
    Outbound::at('2026-11-10 14:00');

    askedApprove($this);
    $held = CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->where('job_id', $this->scene->jobId)->sole());

    expect($held->hold_expires_at?->equalTo(Appointments::at('2026-11-11 12:00')))->toBeTrue()
        ->and(askedOutbound($this)[0]->body)->toEndWith("?\nTermín prosím potvrďte nejpozději ve středu 11. listopadu ve 12:00.");
});

it('nabídka na zítřejší ráno: zákazník má potvrdit do 18:00 den předem, a když už to nejde, do začátku termínu', function (string $approved, string $deadline) {
    askedTurn($this);
    Outbound::at($approved);

    askedApprove($this);

    expect(askedOutbound($this)[0]->body)->toEndWith("?\nTermín prosím potvrďte nejpozději {$deadline}.");
})->with([
    'úterý 10:00' => ['2026-11-10 10:00', 'v úterý 10. listopadu v 18:00'],
    'úterý 17:00' => ['2026-11-10 17:00', 've středu 11. listopadu v 9:00'],
    'úterý 19:00' => ['2026-11-10 19:00', 've středu 11. listopadu v 9:00'],
]);

it('zakázka se dvěma nabídnutými časy: každá zpráva nese lhůtu svého času', function () {
    $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-12 09:00'));
    Outbound::at('2026-11-10 14:00');
    $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-13 09:00'));
    $sentence = fn (string $start) => app(OfferedTimeMessages::class)->deadlineSentence($this->scene->company->id, $this->scene->jobId, Appointments::at($start), Appointments::at('2026-11-10 10:00'));

    expect($sentence('2026-11-12 09:00'))->toBe(OFFER_DEADLINE)
        ->and($sentence('2026-11-13 09:00'))->toBe('Termín prosím potvrďte nejpozději ve středu 11. listopadu ve 12:00.')
        ->and($sentence('2026-11-13 10:00'))->toBeNull();
});

it('zpráva čekající přes noc řekne lhůtu, která ráno ještě běží', function () {
    askedTurn($this, ['parts' => [['date' => '2026-11-11', 'from_time' => '09:00', 'to_time' => null]]]);
    Outbound::at('2026-11-10 23:00');

    askedApprove($this, later: true);
    $sent = askedOutbound($this);

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->held_until?->equalTo(Appointments::at('2026-11-11 08:00')))->toBeTrue()
        ->and(explode("\n", $sent[0]->body)[1] ?? null)->toBe('Termín prosím potvrďte nejpozději ve středu 11. listopadu v 9:00.');
});

it('lhůta na potvrzení by ráno ve chvíli odeslání už skončila: karta nabízí jen „Poslat hned“ (#2550)', function () {
    askedTurn($this, ['parts' => [['date' => '2026-11-11', 'from_time' => '08:00', 'to_time' => null]]]);
    Outbound::at('2026-11-10 23:00');
    $card = askedCards($this)[0];

    expect(array_column(SendAt::offered($this->scene->company, $card), 'send_at'))->toBe(['now']);
});

it('na zákazníkovo „ano“ Bára potvrdí nabídnutý čas stejně jako u nabídky z karty termínu: termín je domluvený', function () {
    askedTurn($this);
    askedApprove($this);
    Rooms::sms($this->scene->company, '777123456', 'Ano, středa v 9 mi sedí.');
    HoldTurns::consumers();

    FakeModel::swap([Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => '2026-11-11T09:00:00+01:00'], id: 'call_accept'), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
    Turns::run($this->scene->company, HoldTurns::room($this->scene));
    HoldTurns::consumers();

    expect(askedAppointments($this))->toBe([[AppointmentState::Agreed, '2026-11-11T09:00:00+01:00']]);
});

it('čas, který mezi kartou a schválením podržel jiný zákazník: podržení selže, zpráva neodejde, karta skončí selháním', function () {
    askedTurn($this);
    $other = $this->scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));

    $card = askedApprove($this);

    expect($card->outcome)->toBe(SettlementOutcome::Failed)
        ->and(askedAppointments($this))->toBe([])
        ->and(askedOutbound($this))->toBe([]);
});

it('čas, který mezi kartou a schválením zabral domluvený termín: nic se nepodrží ani neodejde', function () {
    askedTurn($this);
    $other = $this->scene->otherCustomer();
    $other->agreed(Appointments::slot('2026-11-11 09:00'));
    $before = count(askedOutbound($this));

    $card = askedApprove($this);

    expect($card->outcome)->toBe(SettlementOutcome::Failed)
        ->and(askedAppointments($this))->toBe([])
        ->and(askedOutbound($this))->toHaveCount($before);
});

it('domluvený termín v tom čase kartu nezaloží: Bára řekne s čím a nabídne volno', function () {
    $this->scene->otherCustomer()->agreed(Appointments::slot('2026-11-11 09:00'));

    [$result, $error] = askedTurn($this, checked: false);

    expect([$result, $error])->toBe([OfferAppointmentTool::TIME_TAKEN, true])
        ->and(askedCards($this))->toBe([]);
});

it('čekající žádost jiného zákazníka v tom čase kartu nezaloží: Bára řekne čí a zeptá se', function () {
    $other = $this->scene->otherCustomer();
    $held = $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));

    [$result, $error] = askedTurn($this, checked: false);

    expect($error)->toBeTrue()
        ->and($result)->toStartWith(explode('%s', OfferAppointmentTool::COLLIDES)[0])
        ->and($result)->toContain($held)->toContain($other->customerId)
        ->and(askedCards($this))->toBe([]);
});

it('zákazník jen se zapsaným číslem, bez rozhovoru: karta mu založí místnost a po schválení zpráva odejde SMS na jeho číslo (#1926)', function () {
    $customer = People::create($this->scene->company, 'Jan Novák', '+420602333444');
    $job = Jobs::create($this->scene->company, $customer);
    BlindFake::knows($job, 'zakázka zákazníka bez místnosti z přípravy testu');

    [$result, $error] = askedTurn($this, ['job_id' => $job]);
    $room = CompanyContext::run($this->scene->company->id, fn () => RoomCustomer::roomIdOfPerson($customer));
    $card = askedApprove($this);
    $sent = askedOutbound($this);

    expect([$result, $error])->toBe([OfferAppointmentTool::READY, false])
        ->and($room)->not->toBeNull()
        ->and($card->subject_id)->toBe($room)
        ->and($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and(askedAppointments($this, $job))->toBe([[AppointmentState::AwaitingCustomer, '2026-11-11T09:00:00+01:00']])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->room_id->toBe($room)->channel->toBe('sms')->reply_to_id->toBeNull()->initiated_by->toBe(InitiatedBy::Tradesman)
        // Bářina zpráva bez podpisu řemeslníka; představení přidá až převzetí (#2064 díl 3).
        ->and($sent[0]->body)->toBe('Hodilo by se vám zaměření '.askedTime()."?\n".OFFER_DEADLINE);
});

it('zákazník bez kontaktu: karta nevznikne, místnost taky ne, a Bára nabídne zápis jako domluvený', function () {
    $customer = People::create($this->scene->company, 'Jan Novák', '+420602333444');
    People::unreachable($customer);
    $job = Jobs::create($this->scene->company, $customer);
    BlindFake::knows($job, 'zakázka zákazníka bez kontaktu z přípravy testu');

    [$result, $error] = askedTurn($this, ['job_id' => $job], checked: false);

    expect([$result, $error])->toBe([OfferAppointmentTool::UNREACHABLE, true])
        ->and($result)->toContain('record_agreed_appointment')
        ->and(CompanyContext::run($this->scene->company->id, fn () => RoomCustomer::roomIdOfPerson($customer)))->toBeNull()
        ->and(askedCards($this))->toBe([])
        ->and(askedAppointments($this, $job))->toBe([]);
});

it('bez jeho slov z tahu karta nevznikne', function () {
    [$result, $error] = askedTurn($this, ['said' => 'zeptej se ho na pátek'], checked: false);

    expect([$result, $error])->toBe([HisWordsInTurn::NOT_HIS_WORDS, true])
        ->and(askedCards($this))->toBe([]);
});

it('zpráva bez místa pro čas kartu nezaloží: čas doplňuje kód, ne model', function () {
    [$result, $error] = askedTurn($this, ['text' => 'Hodí se vám středa v 9?'], checked: false);

    expect($error)->toBeTrue()
        ->and($result)->toContain('{time:1}')
        ->and(askedCards($this))->toBe([]);
});

it('zpráva, která den nebo hodinu píše sama vedle místa pro čas, kartu nezaloží: čas by byl ve zprávě dvakrát', function (string $draft) {
    [$result, $error] = askedTurn($this, ['text' => $draft], checked: false);

    expect($error)->toBeTrue()
        ->and($result)->toContain('Den ani hodinu do textu nepiš')
        ->and($result)->toContain(askedTime())
        ->and(askedCards($this))->toBe([]);
})->with([
    'den a datum před místem' => 'Pan Hájek by mohl přijet ve středu 11. listopadu v {time:1} na zaměření. Hodilo by se vám to?',
    'jen den v týdnu' => 'Pan Hájek by mohl přijet ve středu {time:1}. Hodilo by se vám to?',
    'hodina za místem' => 'Pan Hájek by mohl přijet {time:1}, tedy v 9:00. Hodilo by se vám to?',
    'den s měsícem za místem' => 'Pan Hájek by mohl přijet {time:1}, tedy 11. listopadu. Hodilo by se vám to?',
]);

it('zpráva, která říká něco, co neřekl, kartu nezaloží: kontrola proti jeho slovům dostane zprávu s místem a doplněný čas zvlášť', function () {
    [$result, $error] = askedTurn($this, ['text' => 'Hodilo by se vám zaměření {time:1}? Stojí 500 Kč.'], ReplyTurns::checkFinds('Stojí 500 Kč.'), model: $model);
    $checks = array_values(array_filter($model->prompts(), fn ($prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));

    expect($error)->toBeTrue()
        ->and($result)->toContain('Stojí 500 Kč.')
        ->and($checks)->toHaveCount(1)
        ->and(ReplyTurns::checkInput($checks[0])['reply'])->toBe('Hodilo by se vám zaměření {time:1}? Stojí 500 Kč.')
        ->and(ReplyTurns::checkInput($checks[0])['times'])->toBe([['place' => '{time:1}', 'phrase' => askedTime(), 'origin' => 'his_words']])
        ->and(askedCards($this))->toBe([]);
});

it('před odesláním zpráva odejde jen s časem termínu, který čas drží a čeká na zákazníka; jinak tvrzení neplatí', function () {
    askedTurn($this);
    $draft = OFFER_DRAFT;
    $text = 'Hodilo by se vám zaměření '.askedTime().'?';
    $room = HoldTurns::room($this->scene);
    $port = app(OfferedTimeMessages::class);
    $at = Appointments::at('2026-11-11 09:00');
    $refusal = fn (string $sent) => $port->refusal($this->scene->company->id, $room, $this->scene->jobId, $at, $draft, $sent);

    // Bez podrženého termínu tvrzení `appointment` oporu nemá.
    expect($refusal($text))->toBe(ReplyClaims::CHANGED);

    $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    expect($refusal($text))->toBeNull()
        ->and($refusal('Hodilo by se vám zaměření ve čtvrtek?'))->toBe(ReplyClaims::CHANGED);
});

it('zákazník s místností, kterému teď není jak doručit: karta nevznikne a Bára nabídne zápis jako domluvený', function () {
    People::unreachable($this->scene->customerId);

    [$result, $error] = askedTurn($this, checked: false);

    expect([$result, $error])->toBe([OfferAppointmentTool::UNREACHABLE, true])
        ->and(HoldTurns::room($this->scene))->not->toBe('')
        ->and(askedCards($this))->toBe([])
        ->and(askedAppointments($this))->toBe([]);
});

/*
 * Zbytkové riziko přijaté orchestrátorem (review #1780 kolo 1, L2): když po podržení zprávu poslat nejde, termín dál
 * čeká na zákazníka a nic se samo neuvolní; řemeslník to slyší po pravdě stávající cestou neprovedeného řetězu.
 * Zákaz kontaktu ani „mluvím jen já“ zprávu řemeslníka nezastaví a nedosažitelné číslo ji jen zařadí (selže až
 * doručení), proto kanál tady mizí s poslední zprávou zákazníka (jako po výmazu, #73) i s jeho číslem (#1926).
 */
it('kanál zmizí mezi kartou a schválením: čas zůstane podržený, zpráva neodejde a řemeslník i Bára slyší provedený krok a důvod', function () {
    askedTurn($this);
    DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', HoldTurns::room($this->scene))->where('direction', 'inbound')->delete();
    // Bez zprávy zákazníka by šla na zapsané číslo (#1926); kanál mizí až s ním.
    People::unreachable($this->scene->customerId);

    $card = askedApprove($this);
    $reason = 'Zákazníkovi není kam napsat, žádná jeho zpráva tu není.';

    expect($card->outcome)->toBe(SettlementOutcome::Failed)
        ->and(askedAppointments($this))->toBe([[AppointmentState::AwaitingCustomer, '2026-11-11T09:00:00+01:00']])
        ->and(askedOutbound($this))->toBe([])
        ->and(array_last(TradesmanTurns::entries($this->scene)))->toBe(['proposal_outcome', ['starts_turn' => true]]);

    $model = FakeModel::swap([Reply::withText('Čas jsem podržela, ale zprávu poslat nešlo.')]);
    TradesmanTurns::run($this->scene);
    $input = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR)[0];

    expect($input['from'])->toBe(TurnInput::FROM_FAILED_DECISION)
        ->and($input['in_reply_to'])->toMatchArray(['done_steps' => ['hold_for_customer'], 'failure_reason' => $reason])
        ->and($input['outcome']['answer'] ?? null)->toBe("Schváleno, ale nešlo to: {$reason}");
});

/*
 * Karta, na které řemeslník v noci zvolí odklad (zakladatel 9. 12. 2026: „Ano, stejné pravidlo (Doporučeno)“, „Jen v noci
 * 22–6 (Doporučeno)“, „Stejně jako ‚Ráno v …‘ (Doporučeno)“): čas se podrží hned, zpráva zákazníkovi počká na začátek
 * okna zpráv firmy (výchozí Po–Pá 8:00) a věta karty řekne, kdy odejde. Večer před zdí odejde hned.
 */
it('odklad v noci: čas se podrží hned, zpráva počká na ráno a věta to řekne; večer v 19:30 odejde hned', function (string $at, ?string $heldUntil, string $answer) {
    askedTurn($this);
    Outbound::at($at);

    $card = askedApprove($this, later: $heldUntil !== null);
    $sent = askedOutbound($this);

    expect($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and(askedAppointments($this))->toBe([[AppointmentState::AwaitingCustomer, '2026-11-11T09:00:00+01:00']])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->held_until?->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'))->toBe($heldUntil)
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer($card)))->toBe($answer);
})->with([
    'úterý 23:00' => ['2026-11-10 23:00', '2026-11-11 08:00', 'Schváleno: zpráva zákazníkovi čeká a odejde ve středu 11. listopadu v 8:00.'],
    'úterý 5:59' => ['2026-11-10 05:59', '2026-11-10 08:00', 'Schváleno: zpráva zákazníkovi čeká a odejde v úterý 10. listopadu v 8:00.'],
    'pondělí 19:30' => ['2026-11-09 19:30', null, 'Schváleno, je to hotové.'],
]);
