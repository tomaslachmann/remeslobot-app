<?php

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
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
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
 * Zprávy z karet termínů jsou Bářiny (#2064 díl 3, zakladatel 21. 12. 2026: „Ano, vše Bářino (Doporučeno)“): nabídka,
 * přesun i zrušení termínu odejdou jako její vlastní text, ne jako zpráva řemeslníka s podpisem (#1973 tím pro termíny
 * končí). Karta i krok zprávy nesou text bez podpisu; kdo nikdy nepsal, dostane při odeslání její představení i s firmou,
 * kdo psal, představení bez firmy, a druhá zpráva už žádné. Zákaz „mluvím jen já“ zastaví i schválenou zprávu. Přes šev
 * tahu s falešným modelem, schválení karty a skutečného dispečera.
 *
 * | situace | chování |
 * |---|---|
 * | nabídka / přesun / zrušení termínu člověku, který nikdy nepsal | karta bez podpisu, odejde představení Báry s firmou a text karty |
 * | totéž člověku, který už psal | představení bez firmy, bez podpisu |
 * | kontrola diktátu | dostane text, jak ho Bára napsala |
 * | druhá zpráva o termínu (první odešla) | bez představení |
 * | „mluvím jen já“ | zpráva po schválení neodejde |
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

/** Věta se lhůtou, kterou kód připojí za text nabídky a přesunu (#231). */
const VOICE_DEADLINE = "\nTermín prosím potvrďte nejpozději v úterý 10. listopadu ve 12:00.";

const VOICE_OFFER = 'Pan Hájek by mohl přijet na zaměření {time:1}. Hodilo by se vám to?';

const VOICE_CANCEL = 'Pan Hájek {time:1} bohužel nestihne, termín ruším.';

const VOICE_SIGN_OFF = 'Jan Hájek, Hájek podlahy';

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
    $call = fn () => Reply::withToolCall($tool, ['said' => 'zeptej se jí', ...$input], id: 'call_card');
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
    return ['job_id' => test()->scene->jobId, 'kind' => 'survey', 'parts' => [['date' => '2026-11-11', 'from_time' => '09:00', 'to_time' => null]], 'text' => VOICE_OFFER];
}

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

    return array_values(array_map(fn ($prompt) => json_decode(explode("\n", $prompt->messages[0]->content[0]->text, 2)[1], true, flags: JSON_THROW_ON_ERROR)['reply'], $checks));
}

/** Místnost, do které odešla poslední zpráva firmy scény. */
function signCardRoomId(mixed $test): string
{
    return CompanyContext::run($test->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->latest('created_at')->firstOrFail()->room_id);
}

/** Představení Báry, kterým převzetí začne zprávu do místnosti, kam odešla poslední zpráva firmy. */
function voiceOpening(mixed $test): string
{
    return CompanyContext::run($test->scene->company->id, fn () => app(FirstContact::class)->opening($test->scene->company->id, signCardRoomId($test)));
}

it('nabídka termínu člověku, který nikdy nepsal: bez podpisu, odejde představení Báry s firmou a text karty', function () {
    $model = signCardTurn($this, OfferAppointmentTool::NAME, signCardOfferInput(), $error);
    $card = signCardLast($this);
    $text = 'Pan Hájek by mohl přijet na zaměření '.signCardSpoken('2026-11-11 09:00').'. Hodilo by se vám to?';
    $sent = signCardApproveAndSend($this, '2026-11-09 10:02');
    $opening = voiceOpening($this);

    expect($error)->toBeFalse()
        ->and(signCardStepText($card, 'text'))->toBe($text)
        ->and(signCardStepText($card, 'draft'))->toBe(VOICE_OFFER)
        ->and(signCardChecked($model))->toBe([VOICE_OFFER])
        ->and($opening)->toContain('Hájek podlahy')
        ->and($sent->body)->toBe("{$opening} {$text}".VOICE_DEADLINE)->not->toContain(VOICE_SIGN_OFF)
        ->and($sent->ai_disclosure)->toBeTrue()
        ->and(array_column(Outbound::sms(), 'text', 'phone')['+420777555444'] ?? null)->toBe("{$opening} {$text}".VOICE_DEADLINE);
});

it('přesun i zrušení termínu člověku, který nikdy nepsal: bez podpisu, s představením Báry', function (string $tool, array $input, string $local, string $sentence, string $deadline) {
    $agreed = signCardAgreed($this);
    signCardTurn($this, $tool, ['appointment_id' => $agreed, ...$input], $error);
    $text = sprintf($sentence, signCardSpoken($local));
    $card = signCardLast($this);
    $sent = signCardApproveAndSend($this, '2026-11-09 10:02');

    expect($error)->toBeFalse()
        ->and(signCardStepText($card, 'text'))->toBe($text)
        ->and($sent->body)->toBe(voiceOpening($this).' '.$text.$deadline)
        ->and($sent->ai_disclosure)->toBeTrue();
})->with([
    'přesun' => [RescheduleAppointmentTool::NAME, ['parts' => [['date' => '2026-11-12', 'from_time' => '10:00', 'to_time' => null]], 'text' => 'Pan Hájek potřebuje termín přesunout. Hodilo by se vám {time:1}?'], '2026-11-12 10:00', 'Pan Hájek potřebuje termín přesunout. Hodilo by se vám %s?', VOICE_DEADLINE],
    'zrušení' => [CancelAppointmentTool::NAME, ['text' => VOICE_CANCEL], '2026-11-11 09:00', 'Pan Hájek %s bohužel nestihne, termín ruším.', ''],
]);

it('člověk, který už psal: představení Báry bez firmy, bez podpisu', function () {
    $this->scene = $this->writer;
    BlindFake::knows($this->writer->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
    signCardTurn($this, OfferAppointmentTool::NAME, signCardOfferInput(), $error);
    $text = 'Pan Hájek by mohl přijet na zaměření '.signCardSpoken('2026-11-11 09:00').'. Hodilo by se vám to?';
    $sent = signCardApproveAndSend($this, '2026-11-09 10:02');

    expect($error)->toBeFalse()
        ->and(voiceOpening($this))->not->toContain('Hájek podlahy')
        ->and($sent->body)->toBe(voiceOpening($this).' '.$text.VOICE_DEADLINE);
});

it('druhá zpráva o termínu: první odešla s představením, druhá bez něj', function () {
    signCardTurn($this, OfferAppointmentTool::NAME, signCardOfferInput());
    signCardApproveAndSend($this, '2026-11-09 10:02');
    $offered = signCardOfferedId($this);
    BlindFake::knows($offered, 'nabídnutý termín z předchozího kroku testu');
    signCardTurn($this, CancelAppointmentTool::NAME, ['appointment_id' => $offered, 'text' => VOICE_CANCEL]);
    $text = 'Pan Hájek '.signCardSpoken('2026-11-11 09:00').' bohužel nestihne, termín ruším.';

    expect(signCardStepText(signCardLast($this), 'text'))->toBe($text)
        ->and(signCardApproveAndSend($this, '2026-11-09 10:04')->body)->toBe($text);
});

it('kontrola před odesláním: návrh a text vyjdou, změněný text je odmítnutý', function () {
    signCardTurn($this, OfferAppointmentTool::NAME, signCardOfferInput());
    $card = signCardLast($this);
    [$draft, $text] = [signCardStepText($card, 'draft'), signCardStepText($card, 'text')];
    signCardApproveAndSend($this, '2026-11-09 10:02');
    $refusal = fn (string $draft, string $text) => (new OfferedTimeText(app(ClaimKinds::class)))
        ->refusal($this->scene->company->id, signCardRoomId($this), $this->scene->jobId, Appointments::at('2026-11-11 09:00'), $draft, $text);

    expect($refusal($draft, $text))->toBeNull()
        ->and($refusal($draft, $text.' Zavolám.'))->toBe(ReplyClaims::CHANGED);
});

it('„mluvím jen já“: schválená zpráva o termínu neodejde, drží ji jako každou Bářinu zprávu', function () {
    signCardTurn($this, OfferAppointmentTool::NAME, signCardOfferInput(), $error);
    $card = signCardLast($this);
    Outbound::silent($this->scene->company, $this->scene->customerId);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve']);
    HoldTurns::consumers();
    Turns::drainEvents();
    Outbound::dispatch('2026-11-09 10:02');

    expect($error)->toBeFalse()
        ->and(CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->where('proposal_id', $card->id)->exists()))->toBeFalse()
        ->and(Outbound::sms())->toBe([]);
});
