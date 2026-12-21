<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferedTimeText;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\UpdateUserName;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Users\NamedMembers;

/*
 * Podpis první zprávy na kartách termínů (#1973, zbytek #1591). Zakladatel 13. 12. 2026: „Podpis viditelný na kartě
 * (Doporučeno)“. Karta nabídky, přesunu a zrušení termínu člověku, který nikdy nepsal, ukáže text, který už končí
 * „Jan Hájek, Hájek podlahy“, a odejde přesně ten. Podpis je součást návrhu (`draft`), takže ho kontrola před odesláním
 * vyrenderuje stejně; kontrola diktátu dostane text bez něj. Přes šev tahu s falešným modelem, schválení karty a
 * skutečného dispečera. Podpis jako takový (OSVČ, účet bez jména, nezdvojení) je v `DraftSignOffTest`.
 *
 * | situace | chování |
 * |---|---|
 * | nabídka / přesun / zrušení termínu člověku, který nikdy nepsal | text karty končí podpisem, odejde přesně text karty |
 * | totéž člověku, který už psal | bez podpisu |
 * | kontrola diktátu | dostane text bez podpisu |
 * | zpráva o termínu už není první (první odešla) | druhá karta bez podpisu |
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    Outbound::at('2026-11-09 10:00');
    Queue::fake();
    $company = Companies::create('Hájek podlahy');
    $workerId = NamedMembers::add($company, 'Jan Hájek', 'male', null)->id;
    // Scéna s kalendářem a zákazníkem, který psal; ten se v testech bere jako „člověk, který už psal“.
    $this->writer = Appointments::scene($company, workerId: $workerId);
    // Člověk, který nikdy nepsal: zakázka i místnost vznikly z jeho zapsaného čísla.
    $person = People::create($company, 'Jana Nováková', '+420777555444');
    $this->scene = new Appointments($company, $workerId, $person, Jobs::create($company, $person));
    Turns::drainEvents();
    BlindFake::knows($this->scene->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
});

const CARD_SIGNED_OFFER = 'Dobrý den, hodilo by se vám zaměření {time:1}?';

const CARD_SIGNED_CANCEL = 'Dobrý den, {time:1} to bohužel nestihnu, termín ruším.';

const CARD_SIGN_OFF = "\n\nJan Hájek, Hájek podlahy";

/** Čas `$local`, jak ho řekne člověk. */
function signCardSpoken(string $local): string
{
    return SpokenTime::on(Appointments::at($local), Timezone::fromName(Appointments::TIMEZONE));
}

/**
 * Tah řemeslníka, ve kterém Bára zavolá nástroj `$tool` se vstupem `$input`; vrátí falešný model a jestli nástroj skončil chybou.
 *
 * @param  array<string, mixed>  $input
 */
function signCardTurn(mixed $test, string $tool, array $input, ?bool &$error = null): FakeModel
{
    $call = fn () => Reply::withToolCall($tool, ['said' => 'zeptej se jí', 'claims' => TradesmanTurns::saidClaims($test->scene), ...$input], id: 'call_card');
    $model = TradesmanTurns::ask($test->scene, 'Zařiď to a zeptej se jí.', [$call, ReplyTurns::checkPasses(), Reply::withText('Máš to na kartě.')]);
    [[, $error]] = ReplyTurns::results($model);
    Turns::drainEvents();

    return $model;
}

/** Poslední karta schválení firmy. */
function signCardLast(mixed $test): Proposal
{
    return CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail());
}

/** Text zprávy z kroku karty `$step` (řetěz: krok termínu a krok zprávy). */
function signCardStepText(Proposal $card, string $field): string
{
    $steps = $card->payload['command']['input']['steps'];

    return (string) $steps[1]['input'][$field];
}

/** Řemeslník poslední kartu schválí a dispečer odešle zprávu. */
function signCardApproveAndSend(mixed $test, string $at): RoomMessage
{
    $card = signCardLast($test);
    Proposals::answer($test->scene->company, $test->scene->workerId, $card->id, ['decision' => 'approve']);
    HoldTurns::consumers();
    Turns::drainEvents();
    Outbound::dispatch($at);

    return CompanyContext::run($test->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->where('proposal_id', $card->id)->sole());
}

/** Domluvený termín středa 11. 11. 9:00 zakázky scény. */
function signCardAgreed(mixed $test): string
{
    $id = $test->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($id, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');

    return $id;
}

/** Vstup nabídky termínu ve středu v 9. */
function signCardOfferInput(): array
{
    return ['job_id' => test()->scene->jobId, 'kind' => 'survey', 'parts' => [['date' => '2026-11-11', 'from_time' => '09:00', 'to_time' => null]], 'text' => CARD_SIGNED_OFFER];
}

it('nabídka termínu člověku, který nikdy nepsal: karta nese podpis, kontrola diktátu ne, odejde přesně text karty', function () {
    $model = signCardTurn($this, OfferAppointmentTool::NAME, signCardOfferInput(), $error);
    $card = signCardLast($this);
    $text = 'Dobrý den, hodilo by se vám zaměření '.signCardSpoken('2026-11-11 09:00').'?';
    $sent = signCardApproveAndSend($this, '2026-11-09 10:02');
    $checked = signCardChecked($model);

    expect($error)->toBeFalse()
        ->and($card->payload['text'])->not->toContain($text)
        ->and(signCardStepText($card, 'text'))->toBe($text.CARD_SIGN_OFF)
        ->and(signCardStepText($card, 'draft'))->toBe(CARD_SIGNED_OFFER.CARD_SIGN_OFF)
        // Kontrola dostane zprávu, jak ji Bára napsala (místo času, bez podpisu); čas od kódu jde zvlášť (#2064).
        ->and($checked)->toBe([CARD_SIGNED_OFFER])
        ->and($sent->body)->toBe($text.CARD_SIGN_OFF)
        ->and(array_column(Outbound::sms(), 'text', 'phone')['+420777555444'] ?? null)->toBe($text.CARD_SIGN_OFF);
});

it('přesun termínu člověku, který nikdy nepsal: karta nese podpis a odejde přesně text karty', function () {
    $agreed = signCardAgreed($this);
    signCardTurn($this, RescheduleAppointmentTool::NAME, ['appointment_id' => $agreed, 'parts' => [['date' => '2026-11-12', 'from_time' => '10:00', 'to_time' => null]], 'text' => 'Termín bych potřeboval přesunout. Hodilo by se vám {time:1}?'], $error);
    $text = 'Termín bych potřeboval přesunout. Hodilo by se vám '.signCardSpoken('2026-11-12 10:00').'?';

    expect($error)->toBeFalse()
        ->and(signCardStepText(signCardLast($this), 'text'))->toBe($text.CARD_SIGN_OFF)
        ->and(signCardApproveAndSend($this, '2026-11-09 10:02')->body)->toBe($text.CARD_SIGN_OFF);
});

it('zrušení termínu člověku, který nikdy nepsal: karta nese podpis a odejde přesně text karty', function () {
    $agreed = signCardAgreed($this);
    signCardTurn($this, CancelAppointmentTool::NAME, ['appointment_id' => $agreed, 'text' => CARD_SIGNED_CANCEL], $error);
    $text = 'Dobrý den, '.signCardSpoken('2026-11-11 09:00').' to bohužel nestihnu, termín ruším.';

    expect($error)->toBeFalse()
        ->and(signCardStepText(signCardLast($this), 'text'))->toBe($text.CARD_SIGN_OFF)
        ->and(signCardApproveAndSend($this, '2026-11-09 10:02')->body)->toBe($text.CARD_SIGN_OFF);
});

it('člověk, který už psal: karta termínu bez podpisu', function () {
    $this->scene = $this->writer;
    BlindFake::knows($this->writer->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
    signCardTurn($this, OfferAppointmentTool::NAME, signCardOfferInput(), $error);

    expect($error)->toBeFalse()
        ->and(signCardStepText(signCardLast($this), 'text'))->toBe('Dobrý den, hodilo by se vám zaměření '.signCardSpoken('2026-11-11 09:00').'?');
});

it('druhá zpráva o termínu: první odešla, karta je bez podpisu', function () {
    signCardTurn($this, OfferAppointmentTool::NAME, signCardOfferInput());
    signCardApproveAndSend($this, '2026-11-09 10:02');
    $offered = signCardOfferedId($this);
    BlindFake::knows($offered, 'nabídnutý termín z předchozího kroku testu');
    signCardTurn($this, CancelAppointmentTool::NAME, ['appointment_id' => $offered, 'text' => CARD_SIGNED_CANCEL]);

    expect(signCardStepText(signCardLast($this), 'text'))->toBe('Dobrý den, '.signCardSpoken('2026-11-11 09:00').' to bohužel nestihnu, termín ruším.');
});

/** Nabídnutý termín (čeká na zákazníka) zakázky scény. */
function signCardOfferedId(mixed $test): string
{
    return CompanyContext::run($test->scene->company->id, fn () => Appointment::query()->where('job_id', $test->scene->jobId)->firstOrFail()->id);
}

/**
 * Zprávy, které dostala kontrola proti diktátu, v pořadí volání.
 *
 * @return list<string>
 */
function signCardChecked(FakeModel $model): array
{
    $checks = array_filter($model->prompts(), fn ($prompt) => $prompt->purpose === InitiatedMessageCheck::NAME);

    return array_values(array_map(fn ($prompt) => json_decode(explode("\n", $prompt->messages[0]->content[0]->text, 2)[1], true, flags: JSON_THROW_ON_ERROR)['message'], $checks));
}

/** Místnost, do které odešla poslední zpráva firmy scény. */
function signCardRoomId(mixed $test): string
{
    return CompanyContext::run($test->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->latest('created_at')->firstOrFail()->room_id);
}

it('kontrola před odesláním: podepsaný návrh a text vyjdou, změněný text je odmítnutý', function () {
    signCardTurn($this, OfferAppointmentTool::NAME, signCardOfferInput());
    $card = signCardLast($this);
    [$draft, $text] = [signCardStepText($card, 'draft'), signCardStepText($card, 'text')];
    signCardApproveAndSend($this, '2026-11-09 10:02');
    $refusal = fn (string $draft, string $text) => (new OfferedTimeText(app(ClaimKinds::class)))
        ->refusal($this->scene->company->id, signCardRoomId($this), $this->scene->jobId, Appointments::at('2026-11-11 09:00'), $draft, $text);

    expect($refusal($draft, $text))->toBeNull()
        ->and($refusal($draft, $text.' Zavolám.'))->toBe(ReplyClaims::CHANGED)
        // Podpis jen v textu, ne v návrhu: návrh vyjde bez něj, text s ním se liší.
        ->and($refusal(CARD_SIGNED_OFFER, $text))->toBe(ReplyClaims::CHANGED);
});

it('jméno uživatele se složenými závorkami je v podpisu doslovné a zástupná místa neruší', function (string $name) {
    app(Actions::class)->run(Actor::user($this->scene->workerId), new UpdateUserName($this->scene->workerId, $name));
    signCardTurn($this, OfferAppointmentTool::NAME, signCardOfferInput(), $error);
    $text = 'Dobrý den, hodilo by se vám zaměření '.signCardSpoken('2026-11-11 09:00').'?';
    $card = signCardLast($this);

    expect($error)->toBeFalse()
        ->and(signCardStepText($card, 'text'))->toBe($text."\n\n".$name.', Hájek podlahy')
        ->and(signCardStepText($card, 'draft'))->toBe(CARD_SIGNED_OFFER."\n\n".str_replace('{', '{{', $name).', Hájek podlahy')
        ->and(signCardApproveAndSend($this, '2026-11-09 10:02')->body)->toBe($text."\n\n".$name.', Hájek podlahy');
})->with(['Novák {s.r.o.}', 'Novák {time:1}']);

it('návrh, který už končí podpisem, ho nezdvojí', function () {
    $input = signCardOfferInput();
    $input['text'] = CARD_SIGNED_OFFER.CARD_SIGN_OFF;
    signCardTurn($this, OfferAppointmentTool::NAME, $input, $error);
    $text = 'Dobrý den, hodilo by se vám zaměření '.signCardSpoken('2026-11-11 09:00').'?'.CARD_SIGN_OFF;

    expect($error)->toBeFalse()
        ->and(signCardStepText(signCardLast($this), 'text'))->toBe($text)
        ->and(signCardStepText(signCardLast($this), 'draft'))->toBe(CARD_SIGNED_OFFER.CARD_SIGN_OFF);
});

it('dvě karty před odesláním první: podepsané jsou obě', function () {
    signCardTurn($this, OfferAppointmentTool::NAME, signCardOfferInput());
    $first = signCardLast($this);
    $other = ['parts' => [['date' => '2026-11-12', 'from_time' => '10:00', 'to_time' => null]]] + signCardOfferInput();
    signCardTurn($this, OfferAppointmentTool::NAME, $other, $error);
    $second = signCardLast($this);

    expect($error)->toBeFalse()
        ->and($second->id)->not->toBe($first->id)
        ->and(signCardStepText($first, 'text'))->toEndWith(CARD_SIGN_OFF)
        ->and(signCardStepText($second, 'text'))->toEndWith(CARD_SIGN_OFF);
});

it('přesun a zrušení člověku, který už psal: bez podpisu', function () {
    $this->scene = $this->writer;
    BlindFake::knows($this->writer->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
    $agreed = signCardAgreed($this);
    signCardTurn($this, RescheduleAppointmentTool::NAME, ['appointment_id' => $agreed, 'parts' => [['date' => '2026-11-12', 'from_time' => '10:00', 'to_time' => null]], 'text' => 'Termín bych potřeboval přesunout. Hodilo by se vám {time:1}?'], $moved);
    $reschedule = signCardStepText(signCardLast($this), 'text');
    signCardTurn($this, CancelAppointmentTool::NAME, ['appointment_id' => $agreed, 'text' => CARD_SIGNED_CANCEL], $cancelled);

    expect($moved)->toBeFalse()
        ->and($reschedule)->toBe('Termín bych potřeboval přesunout. Hodilo by se vám '.signCardSpoken('2026-11-12 10:00').'?')
        ->and($cancelled)->toBeFalse()
        ->and(signCardStepText(signCardLast($this), 'text'))->toBe('Dobrý den, '.signCardSpoken('2026-11-11 09:00').' to bohužel nestihnu, termín ruším.');
});
