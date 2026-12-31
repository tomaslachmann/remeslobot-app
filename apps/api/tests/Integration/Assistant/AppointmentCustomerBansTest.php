<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\CancelForTradesman\CancelForTradesmanCommand;
use App\Domain\Proposals\Commands\CancelWithoutMessage\CancelWithoutMessageCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\EndedTimeNotice\EndedTimeNoticeReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\SendTimeOffer;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Stops\StopFacts;
use App\Domain\Rooms\Outbound\Stops\StoppedQueue;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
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
use Tests\Support\Proposals\SendAt;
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
 * | nabídka / přesun × „mluvím jen já“ / zákaz kontaktu / „nikdy nezahajuj“ | žádná karta, termín beze změny, žádná zpráva, důvod pro Báru |
 * | zrušení × „mluvím jen já“ / „nikdy nezahajuj“ | karta jen se zrušením, bez otázky na zprávu; po zrušení nic neodešlo a čeká otázka na jednu zprávu |
 * | „ano, napiš mu“ (zakladatel 22. 12. 2026: „Tahle jedna zpráva odejde (Doporučeno)“) | odejde právě ta zpráva, další `write_customer` zákaz dál odmítne |
 * | „ne, zavolám sám“ | nic neodejde, nic dalšího se nezruší |
 * | zrušení × zákaz kontaktu (vyžádal si ho zákazník; i spolu s „mluvím jen já“ i když přijde až po otázce) | zpráva neodejde nikdy, otázka nevznikne |
 * | „ano“ s „Ráno v …“, v noci zákaz kontaktu / nic nového | ráno se stáhne s `contact_refused` / odejde i přes zákaz řemeslníka |
 * | „ano“ s „Ráno v …“, v noci další vlastní zákaz (firma, zakázka termínu; scénář 44, #2537) | ráno neodejde a řemeslník to ví hned při jeho zadání: „ano“ pustilo jen zákazy, které tehdy platily |
 * | „ano“ po začátku zrušeného termínu; termín jiného zákazníka | zpráva neodejde |
 * | „Ráno v 8:00“ × zrušený termín v 7:00 / 8:00 / 9:00 | nenabídne se a odpověď ji odmítne / totéž / nabídne se a projde |
 * | otázku na zprávu založit nejde | zrušení se vrátí, termín platí |
 * | zrušení se zprávou schválené večer, v noci kterýkoli zákaz (#2161) | ráno neodejde |
 * | „nikdy nezahajuj“ na člověku a povolení na zakázce A (#137) × nabídka na A / B | projde kontrolou diktátu / nic nevznikne |
 * | karta s nabídkou čeká, pak „nikdy nezahajuj“ na zakázce nebo na člověku (#137) | schválení nic nepošle |
 * | „nikdy nezahajuj“ jen na zakázce A (#260 b2) × nabídka na zakázce A / B | u A nic nevznikne a Bára dostane důvod, u B nabídka projde kontrolou diktátu |
 */

uses(CleanDatabase::class);

dataset('appointment bans', [
    '„mluvím jen já“' => [fn ($test) => Outbound::silent($test->scene->company, $test->scene->customerId), CustomerBans::SILENT],
    'zákaz kontaktu' => [bansRefuse(...), CustomerBans::REFUSED],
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

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * Tah řemeslníka, ve kterém Bára zavolá `$tool` se vstupem `$input` a pak odpoví; kontrola diktátu v scénáři modelu
 * je jen s `$checked`, jinak by ji tah nedostal. Vrátí první odstavec výsledku nástroje, jestli je to chyba, a počet volání modelu.
 *
 * @param  array<string, mixed>  $input
 * @return array{0: string, 1: bool, 2: int}
 */
function bansTurn(mixed $test, string $tool, array $input, bool $checked = false): array
{
    $call = fn () => Reply::withToolCall($tool, ['said' => 'napiš jí to', ...$input], id: 'call_ban');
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

/** Zákazník požádal, ať mu Bára nepíše. */
function bansRefuse(mixed $test): void
{
    expect(CompanyActions::run($test->scene->company, new SetContactRefusal($test->scene->customerId, true))->ok())->toBeTrue();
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

/**
 * Karty schválení firmy scény od nejstarší.
 *
 * @return list<Proposal>
 */
function bansCards(mixed $test): array
{
    return CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->orderBy('created_at')->orderBy('id')->get()->all());
}

/** Řemeslník řekne `$said` ke kartě `$card` a Bára to zapíše jako `$decision` přes `answer_card`; vykonavatel doběhne. */
function bansSays(mixed $test, Proposal $card, string $said, string $decision, bool $later = false): FakeModel
{
    $test->travel(1)->minutes();
    BlindFake::knows($card->id, 'karta z open_proposals; test ji čte z databáze');
    $model = TradesmanTurns::ask($test->scene, $said, [
        Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card->id, 'said' => $said, 'answer' => $later ? SendAt::later($test->scene->company, $card->id) : SendAt::tapped($test->scene->company, $card->id, ['decision' => $decision])], id: 'call_answer_'.$decision),
        Reply::withText('Dobře.'),
    ]);
    HoldTurns::consumers();
    Turns::drainEvents();

    return $model;
}

/** Zákaz `$ban`, zrušení středečního termínu a jeho „jo, zruš to“; vrátí čekající kartu se zprávou o zrušení. */
function bansCancelled(mixed $test, Closure $ban): Proposal
{
    $ban($test);
    bansTurn($test, CancelAppointmentTool::NAME, ['appointment_id' => $test->agreedId, 'text' => BANS_CANCEL], checked: true);
    bansSays($test, bansCards($test)[0], 'Jo, zruš to.', 'approve');

    return bansCards($test)[1];
}

/** Zpráva Báry o zrušení, jak ji zákazník dostane. */
const BANS_CANCEL = 'Pan Hájek {time:1} bohužel nestihne, termín ruší.';

dataset('tradesman bans', [
    '„mluvím jen já“' => [fn ($test) => Outbound::silent($test->scene->company, $test->scene->customerId), CustomerBans::SILENT],
    '„nikdy nezahajuj“' => [fn ($test) => Rules::agree($test->scene->company, 'never_initiate', 'person', $test->scene->customerId, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']), CustomerBans::NEVER],
]);

it('zákaz od řemeslníka u zrušení: nejdřív jen schválení zrušení bez otázky na zprávu; po zrušení nic neodešlo a čeká otázka na jednu zprávu', function (Closure $ban) {
    $ban($this);

    [$result, $error, $calls] = bansTurn($this, CancelAppointmentTool::NAME, ['appointment_id' => $this->agreedId, 'text' => BANS_CANCEL], checked: true);
    $cards = bansCards($this);

    expect([$result, $error])->toBe([CancelAppointmentTool::READY_SILENT, false])
        // Zprávu, která po „ano“ odejde, kontrola proti jeho slovům viděla.
        ->and($calls)->toBe(3)
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->payload['command']['type'])->toBe(CancelWithoutMessageCommand::NAME)
        ->and(bansAppointments($this)[0][0])->toBe(AppointmentState::Agreed->value);

    bansSays($this, $cards[0], 'Jo, zruš to.', 'approve');
    [, $notice] = bansCards($this);

    expect(Proposals::load($this->scene->company, $cards[0]->id)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(bansAppointments($this)[0][0])->toBe(AppointmentState::Cancelled->value)
        ->and($notice->payload['command']['type'])->toBe(CustomerReplyCommand::NAME)
        ->and($notice->payload['command']['input']['content'])->toBe(EndedTimeNoticeReply::NAME)
        ->and($notice->payload['text'])->toContain('je zrušený')
        ->and($notice->turn_id)->toBe($cards[0]->turn_id)
        // Karta ví, ze které vznikla: podle toho je po zrušení v rozhovoru na řadě (#2336).
        ->and($notice->follows_id)->toBe($cards[0]->id)
        ->and($notice->outcome)->toBeNull()
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toContain(CancelWithoutMessageCommand::NOTE)
        ->and(bansCardsAndSent($this))->toBe([2, 0]);
})->with('tradesman bans');

it('„ano, napiš mu“: odejde právě ta jedna Bářina zpráva a další write_customer témuž zákazníkovi hned neodejde', function (Closure $ban, string $reason) {
    $notice = bansCancelled($this, $ban);

    bansSays($this, $notice, 'Ano, napiš mu.', 'approve');
    $sent = Outbound::outgoing($this->scene->company, $notice->subject_id);

    expect(Proposals::load($this->scene->company, $notice->id)->outcome)->toBe(SettlementOutcome::Approved)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->body)->toContain('bohužel nestihne, termín ruší.')
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Tradesman)
        ->and($sent[0]->author_kind)->not->toBe(AuthorKind::Tradesman);

    $this->travel(1)->minutes();
    BlindFake::knows($this->scene->customerId, 'zákazník scény z přípravy testu');
    $model = TradesmanTurns::ask($this->scene, 'A napiš mu ještě, ať pošle fotky.', [
        fn () => Reply::withToolCall(WriteCustomerTool::NAME, ['person_id' => $this->scene->customerId, 'text' => 'Pošlete nám prosím fotky.', 'topic' => 'messages'], id: 'call_write'),
        Reply::withText('Nepíšu mu.'),
    ]);

    [[$text, $isError]] = ReplyTurns::results($model);
    // Na pokyn proti vlastní dohodě se zeptá karta (#2537); zákazník první zprávu ještě nedostal, takže Bára nejdřív dostane větu o představení.
    expect($isError)->toBeTrue()
        ->and($text)->toStartWith($reason === CustomerBans::NEVER ? 'Nic neodešlo: zprávu zákazníkovi' : $reason)
        ->and(Outbound::outgoing($this->scene->company, $notice->subject_id))->toHaveCount(1);
})->with('tradesman bans');

it('otázka na zprávu je na řadě jen hned po zrušení: po další jeho větě a odpovědi Báry o něčem jiném ji „Ano.“ nezapíše (#2336)', function () {
    $notice = bansCancelled($this, fn ($test) => Outbound::silent($test->scene->company, $test->scene->customerId));
    $this->travel(1)->minutes();
    // První další tah ještě může nést výsledek zrušení jako vstup; druhý už ne.
    TradesmanTurns::ask($this->scene, 'Kolik mám zítra zakázek?', [Reply::withText('Dvě.')]);
    $this->travel(1)->minutes();
    TradesmanTurns::ask($this->scene, 'A pozítří?', [Reply::withText('Jednu.')]);

    $model = bansSays($this, $notice, 'Ano.', 'approve');

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(Proposals::load($this->scene->company, $notice->id)->outcome)->toBeNull()
        ->and(bansCardsAndSent($this))->toBe([2, 0]);
});

it('výsledek zrušení dostane až další tah: po jeho odpovědi je otázka na zprávu pořád na řadě a „Ano, napiš mu.“ ji zapíše (#2336 kolo 3 L2)', function () {
    $notice = bansCancelled($this, fn ($test) => Outbound::silent($test->scene->company, $test->scene->customerId));
    $this->travel(1)->minutes();
    // Tah, který kartu zrušení vyřídil, už poslední odpověď nenapsal; tenhle výsledek zrušení jen dostal jako vstup.
    TradesmanTurns::ask($this->scene, 'Kolik mám zítra zakázek?', [Reply::withText('Dvě.')]);

    $model = bansSays($this, $notice, 'Ano, napiš mu.', 'approve');

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(Proposals::load($this->scene->company, $notice->id)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(Outbound::outgoing($this->scene->company, $notice->subject_id))->toHaveCount(1);
});

it('„ne, zavolám sám“: zpráva neodejde a žádný další termín se nezruší', function (Closure $ban) {
    $other = $this->scene->agreed(Appointments::slot('2026-11-13 09:00'));
    $notice = bansCancelled($this, $ban);

    bansSays($this, $notice, 'Ne, zavolám mu sám.', 'decline');
    $states = CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->pluck('state', 'id')->all());

    expect(Proposals::load($this->scene->company, $notice->id)->outcome)->toBe(SettlementOutcome::Declined)
        ->and($states[$this->agreedId])->toBe(AppointmentState::Cancelled)
        ->and($states[$other])->toBe(AppointmentState::Agreed)
        ->and(bansCardsAndSent($this))->toBe([2, 0]);
})->with('tradesman bans');

it('zákaz kontaktu od zákazníka: zrušení proběhne, Bára se na zprávu neptá, jen oznámí, že mu má dát vědět řemeslník; i když platí i „mluvím jen já“', function (bool $silentToo) {
    bansRefuse($this);
    if ($silentToo) {
        Outbound::silent($this->scene->company, $this->scene->customerId);
    }

    [$result, $error, $calls] = bansTurn($this, CancelAppointmentTool::NAME, ['appointment_id' => $this->agreedId, 'text' => BANS_CANCEL]);
    $card = bansCards($this)[0];
    bansSays($this, $card, 'Jo, zruš to.', 'approve');

    expect([$result, $error, $calls])->toBe([CancelAppointmentTool::READY_REFUSED.' '.CancelAppointmentTool::REFUSED, false, 2])
        ->and($card->payload['command']['type'])->toBe(CancelForTradesmanCommand::NAME)
        ->and(bansAppointments($this)[0][0])->toBe(AppointmentState::Cancelled->value)
        ->and(bansCardsAndSent($this))->toBe([1, 0]);
})->with(['jen zákaz kontaktu' => [false], 'i „mluvím jen já“' => [true]]);

it('zákazník požádal, ať mu nepíše, až po vzniku otázky: „ano“ zprávu nepošle', function (Closure $ban) {
    $notice = bansCancelled($this, $ban);
    bansRefuse($this);

    bansSays($this, $notice, 'Ano, napiš mu.', 'approve');

    expect(Proposals::load($this->scene->company, $notice->id)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(bansCardsAndSent($this)[1])->toBe(0);
})->with('tradesman bans');

it('povolení je vázané na zrušený termín: zpráva o termínu, který pořád platí, neodejde', function () {
    $card = Proposals::approval($this->scene->company, HoldTurns::room($this->scene), ['type' => CustomerReplyCommand::NAME, 'input' => CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => 'Termín ruším.', 'appointment_id' => $this->agreedId], null, EndedTimeNoticeReply::NAME)->input]);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'approve']);
    HoldTurns::consumers();
    Turns::drainEvents();

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(bansCardsAndSent($this)[1])->toBe(0);
});

it('„nikdy nezahajuj“ na jedné zakázce drží zprávu o termínu té zakázky, jiné zakázky téhož zákazníka ne', function (bool $banned) {
    $other = Jobs::create($this->scene->company, $this->scene->customerId, 'Kuchyň Nováková');
    BlindFake::knows($other, 'druhá zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
    Rules::agree($this->scene->company, 'never_initiate', 'job', $this->scene->jobId, Rules::COMPOSED, ['forbids' => true]);
    $input = bansOffer($banned ? $this->scene->jobId : $other);

    [$result, $error, $calls] = bansTurn($this, OfferAppointmentTool::NAME, $input, checked: ! $banned);

    expect($banned ? [$result, $error, $calls] : [$error, $calls])->toBe($banned ? [OfferAppointmentTool::NOT_RAISED.CustomerBans::NEVER, true, 2] : [false, 3])
        // Karta, nebo rovnou podržený čas na jiné zakázce: u zákazu ani jedno.
        ->and(bansCardsAndSent($this)[0] + CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->where('job_id', $other)->count()) > 0)->toBe(! $banned);
})->with(['nabídka na zakázce se zákazem' => [true], 'nabídka na jiné zakázce' => [false]]);

/** Vstup nabídky zaměření na čtvrtek 9:00 pro zakázku `$job`. @return array<string, mixed> */
function bansOffer(string $job): array
{
    return ['job_id' => $job, 'kind' => 'survey', 'parts' => [['date' => '2026-11-12', 'from_time' => '09:00', 'to_time' => null]], 'text' => 'Pan Hájek by mohl přijet na zaměření {time:1}. Hodilo by se vám to?'];
}

it('zákaz na člověku a povolení na zakázce termínu: nabídka projde kontrolou diktátu, na jiné zakázce ne (#137)', function (bool $own) {
    $other = Jobs::create($this->scene->company, $this->scene->customerId, 'Kuchyň Nováková');
    Rules::agree($this->scene->company, 'never_initiate', 'person', $this->scene->customerId, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($this->scene->company, 'never_initiate', 'job', $own ? $this->scene->jobId : $other, Rules::COMPOSED, ['forbids' => false]);

    [$result, $error] = bansTurn($this, OfferAppointmentTool::NAME, bansOffer($this->scene->jobId), checked: $own);

    expect($error)->toBe(! $own)
        ->and($own ? '' : $result)->toBe($own ? '' : OfferAppointmentTool::NOT_RAISED.CustomerBans::NEVER);
})->with(['povolení na zakázce termínu' => true, 'povolení na jiné zakázce' => false]);

it('karta s nabídkou času čeká a zákaz přijde až pak: schválení nic nepošle, na zakázce stejně jako na člověku (#137)', function (string $scope) {
    bansTurn($this, OfferAppointmentTool::NAME, bansOffer($this->scene->jobId), checked: true);
    [$card] = bansCards($this);
    Rules::agree($this->scene->company, 'never_initiate', $scope, $scope === 'job' ? $this->scene->jobId : $this->scene->customerId, Rules::COMPOSED, ['forbids' => true]);

    bansSays($this, $card, 'Jo, pošli to.', 'approve');

    expect(Proposals::load($this->scene->company, $card->id)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(bansCardsAndSent($this)[1])->toBe(0);
})->with(['na zakázce' => 'job', 'na člověku' => 'person']);

/** Je večer 9. 11. 23:00 (hodiny PHP i databáze) a odchozí zprávy se doopravdy odesílají. */
function bansEvening(): void
{
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 23:00');
}

/** Řemeslník schválí kartu `$card` s odkladem; vrátí zprávu, která čeká na ráno. */
function bansMorning(mixed $test, Proposal $card): RoomMessage
{
    Proposals::answer($test->scene->company, $test->scene->workerId, $card->id, SendAt::later($test->scene->company, $card->id));
    HoldTurns::consumers();
    Turns::drainEvents();
    [$held] = Outbound::outgoing($test->scene->company, $card->subject_id);
    expect($held->held_until)->not->toBeNull();

    return $held;
}

it('„ano“ s „Ráno v …“: zákaz řemeslníka zprávu ráno nezastaví, zákaz kontaktu, který přišel v noci, ano', function (Closure $ban, string $reason, bool $refused) {
    bansEvening();
    $notice = bansCancelled($this, $ban);
    $route = fn () => CompanyContext::run($this->scene->company->id, fn () => app(CustomerReplyCommand::class)->route($notice->payload['command']['input'], $notice));
    // Karta ukazuje, kudy zpráva půjde: zákaz, který „ano“ pustí, ji nezastaví ani tam.
    expect($route())->not->toBeNull();
    $held = bansMorning($this, $notice);
    if ($refused) {
        bansRefuse($this);
        expect($route())->toBeNull();
    }
    Outbound::dispatch('2026-11-10 08:05');
    $message = Outbound::message($this->scene->company, $held->id);

    expect([$message->status, $message->status_reason])->toBe($refused ? [OutboundStatus::Withdrawn, ClaimMessage::CONTACT_REFUSED] : [OutboundStatus::Sent, null])
        ->and($message->body)->toContain('bohužel nestihne, termín ruší.');
})->with('tradesman bans')->with(['bez zákazu kontaktu' => [false], 'v noci zákaz kontaktu' => [true]]);

it('„ano“ s „Ráno v …“, v noci další vlastní zákaz: zprávu stáhne pod sebou a řemeslník to ví hned (scénář 44, #2537)', function (Closure $ban, string $reason, Closure $later) {
    bansEvening();
    $held = bansMorning($this, bansCancelled($this, $ban));
    $note = fn (): ?string => CompanyContext::run($this->scene->company->id, fn () => app(StoppedQueue::class)->note());
    $before = $note();
    Outbound::at('2026-11-10 01:00');
    expect($later($this)->ok())->toBeTrue();
    $after = $note();
    Outbound::dispatch('2026-11-10 08:05');

    expect($before)->toBeNull()
        ->and((string) $after)->toContain(StopFacts::why(ClaimMessage::AGREEMENT_FORBIDS))
        ->and(Outbound::message($this->scene->company, $held->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::AGREEMENT_FORBIDS);
})->with('tradesman bans')->with([
    'pro celou firmu' => [fn ($test) => Rules::agree($test->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true])],
    'na zakázce termínu' => [fn ($test) => Rules::agree($test->scene->company, 'never_initiate', 'job', $test->scene->jobId, Rules::COMPOSED, ['forbids' => true])],
]);

it('zpráva o zrušeném termínu platí do jeho začátku: „ano“ po něm ji nepošle a zpráva z fronty se po něm stáhne', function (Closure $ban) {
    bansEvening();
    $notice = bansCancelled($this, $ban);
    $held = bansMorning($this, $notice);
    Outbound::dispatch('2026-11-11 09:05');

    expect($held->valid_until?->equalTo(Appointments::at('2026-11-11 09:00')))->toBeTrue()
        ->and(Outbound::message($this->scene->company, $held->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::PAST_VALID_UNTIL);

    $late = Proposals::approval($this->scene->company, $notice->subject_id, ['type' => CustomerReplyCommand::NAME, 'input' => $notice->payload['command']['input']]);
    Proposals::answer($this->scene->company, $this->scene->workerId, $late, ['decision' => 'approve']);
    HoldTurns::consumers();
    Turns::drainEvents();

    expect(Proposals::load($this->scene->company, $late)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(Outbound::outgoing($this->scene->company, $notice->subject_id))->toHaveCount(1);
})->with('tradesman bans');

it('odklad se nabídne jen u termínu, který ráno ještě nezačal; jinak ho odmítne i odpověď a „Poslat hned“ projde', function (string $starts, ?string $morning) {
    $this->agreedId = $this->scene->agreed(Appointments::slot("2026-11-10 {$starts}"));
    BlindFake::knows($this->agreedId, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');
    bansEvening();
    $notice = bansCancelled($this, fn ($test) => Outbound::silent($test->scene->company, $test->scene->customerId));
    $offered = array_column(SendAt::offered($this->scene->company, $notice), SendTimeOffer::ANSWER);
    $answer = fn (array $answer) => Proposals::answer($this->scene->company, $this->scene->workerId, $notice->id, ['decision' => 'approve', ...$answer]);
    $result = $answer([SendTimeOffer::ANSWER => '2026-11-10T07:00:00Z']);

    expect($offered)->toBe($morning === null ? ['now'] : [$morning, 'now'])
        ->and($result->ok())->toBe($morning !== null)
        ->and($result->rejectionCode(''))->toBe($morning === null ? 'send_time_changed' : '');
    if ($morning === null) {
        expect(Proposals::load($this->scene->company, $notice->id)->outcome)->toBeNull()
            ->and($answer([SendTimeOffer::ANSWER => SendTimeOffer::NOW])->ok())->toBeTrue();
    }
})->with([
    'v 7:00 ne' => ['07:00', null],
    'v 8:00, právě na začátku okna, ne' => ['08:00', null],
    'v 9:00 ano' => ['09:00', '2026-11-10T07:00:00Z'],
]);

it('zrušený termín jiného zákazníka zprávu do téhle místnosti nepustí', function () {
    $other = $this->scene->otherCustomer();
    $appointment = $other->agreed(Appointments::slot('2026-11-13 09:00'));
    $version = (int) CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->whereKey($appointment)->value('version'));
    Appointments::ok(CompanyActions::run($this->scene->company, new CancelForTradesman($appointment, $version), actor: $this->scene->tradesman()));
    $answered = function (Appointments $scene) use ($appointment): ?SettlementOutcome {
        $card = Proposals::approval($scene->company, HoldTurns::room($scene), ['type' => CustomerReplyCommand::NAME, 'input' => CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => 'Termín ruším.', 'appointment_id' => $appointment], null, EndedTimeNoticeReply::NAME)->input]);
        Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => 'approve']);
        HoldTurns::consumers();
        Turns::drainEvents();

        return Proposals::load($scene->company, $card)->outcome;
    };

    expect($answered($this->scene))->toBe(SettlementOutcome::Failed)
        ->and(bansCardsAndSent($this)[1])->toBe(0)
        // Jeho vlastní místnost zprávu o tomtéž termínu pošle.
        ->and($answered($other))->toBe(SettlementOutcome::Approved)
        ->and(bansCardsAndSent($this)[1])->toBe(1);
});

it('otázku na zprávu založit nejde: zrušení se vrátí a termín dál platí', function () {
    $before = bansAppointments($this);
    $input = CompanyContext::run($this->scene->company->id, fn () => CancelWithoutMessageCommand::input(Appointment::query()->findOrFail($this->agreedId), Company::current()->timezone, 'Termín ruším.', 'Mám mu to napsat?'));
    // Karta mimo místnost zákazníka: termín zrušit jde, zprávu z ní ne.
    $card = Proposals::id(Proposals::raise($this->scene->company, 'approval', ['text' => 'Můžu termín zrušit?', 'command' => ['type' => CancelWithoutMessageCommand::NAME, 'input' => $input]], $this->scene->workerId, subjectType: 'conversation'));
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'approve']);
    HoldTurns::consumers();
    Turns::drainEvents();

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(bansAppointments($this))->toBe($before)
        ->and(bansCardsAndSent($this))->toBe([1, 0]);
});

it('zrušení se zprávou schválené večer a v noci zákaz: termín je zrušený, zpráva ráno neodejde', function (Closure $ban, string $code) {
    bansEvening();
    bansTurn($this, CancelAppointmentTool::NAME, ['appointment_id' => $this->agreedId, 'text' => BANS_CANCEL], checked: true);
    [$card] = bansCards($this);
    bansSays($this, $card, 'Jo, zruš to.', 'approve', later: true);
    [$held] = Outbound::outgoing($this->scene->company, $card->subject_id);
    $ban($this);
    Outbound::dispatch('2026-11-10 08:05');

    expect($held->held_until)->not->toBeNull()
        ->and(bansAppointments($this)[0][0])->toBe(AppointmentState::Cancelled->value)
        ->and(Outbound::message($this->scene->company, $held->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe($code);
})->with([
    '„mluvím jen já“' => [fn ($test) => Outbound::silent($test->scene->company, $test->scene->customerId), ClaimMessage::SILENT_MODE],
    'zákaz kontaktu' => [bansRefuse(...), ClaimMessage::CONTACT_REFUSED],
    '„nikdy nezahajuj“' => [fn ($test) => Rules::agree($test->scene->company, 'never_initiate', 'person', $test->scene->customerId, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']), ClaimMessage::AGREEMENT_FORBIDS],
]);
