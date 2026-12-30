<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\People\Actions\MergePersons;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Karta, na kterou se Bára ptá kvůli střetu dvou dohod (#2537; zakladatel 29. 12. 2026: „Kříží se dvě dohody
 * (Recommended)“), přes API jako telefon. Mlčení není souhlas: bez odpovědi Bára čeká.
 *
 * | situace | výsledek |
 * |---|---|
 * | zákaz zpráv firmy × Novák „ve všem jednej sama“, vlastní zpráva | karta řekne obě dohody a nabídne jen „u tohoto zákazníka“ |
 * | … volba přijatá | zpráva odejde a další taky, bez karty; Dvořákovi platí zákaz dál |
 * | … jen „Schválit“ | odejde jedna zpráva, příště se zeptá znovu |
 * | zákaz na zakázce × Novák „nabídky připomínej sama“, šablona | totéž v oblasti připomínek |
 * | „zprávy piš sama“ × „u peněz se ptej“, vlastní text o penězích (téma od modelu) | totéž; jen výchozí povolení zpráv střet není |
 * | role × skupina, vlastní text | totéž |
 * | volba na kartě šablony | platí i pro vlastní text s odhadnutým tématem, zákaz a jiné „zeptej se“ ho drží |
 * | střet, který by volba nevyřešila (téma od modelu, kontaktní osoba) | věta ano, volba ne |
 * | zákaz mezitím přibyl (u zákazníka, přes téma od modelu) | volba zmizí a stará karta s ní je odmítnutá |
 * | střet mezitím zmizel: povoleno / jen „zeptej se“ / zákaz | karta se potvrdí bez dohody / běžná dohoda, žádný střet neřeší / odmítnuto |
 * | dvě karty s touž volbou potvrzené zároveň | potvrdí se obě, dohoda jedna |
 * | zákaz řečený až po volbě: na téže i na nové zakázce, firemní v užší oblasti | zase střet a karta, nová volba ho vyřeší a dřívější vyřešené zůstanou |
 * | firemní zákaz téže oblasti po volbě | platí dál přesnější dohoda u zákazníka |
 * | sloučení lidí | vyřešený střet se nepřenese |
 * | karta „jen tuhle jednu zprávu“ proti zákazu (#2569) | bez věty o střetu a bez volby; výjimku ze zákazů nese jen ona |
 * | přednost od Báry (`propose_rule`) | nenabízí se a odmítne se |
 * | jiná firma | její střet, karty ani přednost se nemění |
 */

uses(CleanDatabase::class);

const CROSSED_PATH = '/companies/{company}/proposals';

const CROSSED_BECAUSE = 'Ptám se, protože se tu kříží dvě naše dohody: „Běžné zprávy zákazníkům sama nepiš.“ a „Ve všem jednej sama.“';

const CROSSED_CUSTOMER = ['area' => 'messages', 'for' => 'customer'];

beforeEach(function () {
    ['company' => $this->company, 'agreed' => $this->agreed, 'novak' => $this->novak, 'room' => $this->room, 'job' => $this->job] = QuoteFollowUps::scene();
    ['token' => $this->token, 'user' => $user] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->company, $user);
    $this->member = $user->id;
    $this->clock = 5;
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Další zápis je až po předchozím, ať je dohoda novější. */
function crossedLater(mixed $test): void
{
    Outbound::at(sprintf('2026-11-23 10:%02d', $test->clock++));
}

/** Dohoda, kterou řemeslník potvrdil. @param array<string, mixed> $params */
function crossedAgree(mixed $test, string $kind, string $scope, ?string $id, array $params): string
{
    // Výchozí dohodu firmy o téže oblasti nahradí.
    $default = $kind === 'autonomy' && $scope === 'company' ? $test->agreed[$params['area'] ?? ''] ?? null : null;
    $rule = Rules::id(Rules::agree($test->company, $kind, $scope, $id, Rules::COMPOSED, $params, supersedes: $default));
    crossedLater($test);

    return $rule;
}

/** Zákaz zpráv firmy, který se kříží s Novákovým „ve všem jednej sama“; vrátí ID zákazu a povolení. @return array{string, string} */
function crossedMessages(mixed $test): array
{
    $act = crossedAgree($test, 'autonomy', 'person', $test->novak, ['level' => 'act']);

    return [crossedAgree($test, 'never_initiate', 'company', null, ['forbids' => true, 'topic' => 'messages']), $act];
}

/** Myšlení nad zakázkou `$job`, ve kterém Bára napíše zákazníkovi vlastními slovy; `$stopped` = pojistka ji odmítne dřív, než běží kontrola. */
function crossedWrite(mixed $test, string $job, string $text, string $topic = 'messages', bool $stopped = false): void
{
    crossedLater($test);
    CompanyActions::run($test->company, new RecordCue('job', $job, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $test->company->timezone->localDate(now())));
    $write = Reply::withToolCall(WriteCustomerTool::NAME, ['text' => $text, 'topic' => $topic], id: 'call_write');
    FakeModel::swap($stopped ? [$write, ReplyTurns::silent('agreement_forbids')] : [$write, ReplyTurns::checkPasses(), ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($test->company->id, 'job', $job, AssistantMode::Watcher);
}

/** @return list<string> zprávy, které Bára v místnosti zařadila vlastními slovy */
function crossedSent(mixed $test, string $room): array
{
    return array_values(array_map(fn ($message) => $message->body, array_filter(Outbound::outgoing($test->company, $room), fn ($message) => $message->template === null)));
}

/** Souhlasy, se kterými zprávy vlastními slovy stojí ve frontě. @return list<string|null> */
function crossedConsents(mixed $test): array
{
    return array_values(array_map(fn ($message) => $message->act['consent'] ?? null, array_filter(Outbound::outgoing($test->company, $test->room), fn ($message) => $message->template === null)));
}

/** Karty ke schválení, jak je dostane telefon. @return list<array<string, mixed>> */
function crossedCards(mixed $test): array
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', CROSSED_PATH);

    return array_values(array_filter($list->json('proposals'), fn (array $card): bool => $card['type'] === 'approval'));
}

/** Volby „příště se neptat“ karty. @param array<string, mixed> $card @return list<array<string, mixed>> */
function crossedOffered(array $card): array
{
    return array_column($card['answer_options'], 'allow');
}

/** @param array<string, mixed>|null $allow */
function crossedApprove(mixed $test, string $card, ?array $allow = null): mixed
{
    crossedLater($test);
    $response = $test->withToken($test->token)->postJson("/api/companies/{$test->company->id}/proposals/{$card}/answer", ['answer' => ['decision' => 'approve', ...($allow === null ? [] : ['allow' => $allow])]], IdempotencyKey::header());
    Turns::drainEvents();
    crossedLater($test);

    return $response;
}

/** Dohody s vyřešeným střetem: rozsah, parametry. @return list<array{?string, ?string, array<string, mixed>}> */
function crossedPrevailing(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn (): array => array_values(array_map(
        fn (RuleInEffect $rule): array => [$rule->scopeType, $rule->scopeId, $rule->params],
        array_filter(app(RulesInEffect::class)->everything(), fn (RuleInEffect $rule): bool => $rule->settles !== []),
    )));
}

/** Karta s vlastním textem, kterou nezaložilo myšlení; `$input` je zpráva, na kterou navazuje, `$released` ptá se jen na tuhle jednu proti dohodě. */
function crossedCard(mixed $test, ?string $input = null, string $topic = 'messages', ?string $released = null): string
{
    $call = CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => 'Dobrý den, přijedeme v osm.', 'topic' => $topic, ...($released === null ? [] : ['released' => true, 'released_rules' => [$released]])], $input, OwnTextReply::NAME);

    return Proposals::approval($test->company, $test->room, ['type' => $call->name, 'input' => $call->input]);
}

it('celá cesta: karta řekne střet, „u tohoto zákazníka se příště neptat“ ho u Nováka vyřeší a Dvořákovi platí zákaz dál', function () {
    crossedMessages($this);
    $dvorak = People::create($this->company, 'Petr Dvořák', '+420602111222');
    $dvorakRoom = (string) Rooms::sms($this->company, '+420602111222', 'Dobrý den, kdy přijedete?')->roomId;
    $dvorakJob = Jobs::create($this->company, $dvorak, 'Schody');

    crossedWrite($this, $this->job, 'Dobrý den, první zpráva.');
    $cards = crossedCards($this);
    expect($cards)->toHaveCount(1)
        ->and($cards[0]['payload']['text'])->toBe('Komu: Jan Novák, +420 777 123 456. Napsala bych takhle. Můžu to poslat?')
        ->and($cards[0]['asks_because'])->toBe(CROSSED_BECAUSE)
        ->and(crossedOffered($cards[0]))->toBe([CROSSED_CUSTOMER])
        ->and(crossedSent($this, $this->room))->toBe([]);

    crossedApprove($this, $cards[0]['id'], CROSSED_CUSTOMER)->assertOk();
    expect(crossedSent($this, $this->room))->toBe(['Dobrý den, první zpráva.'])
        ->and(crossedPrevailing($this))->toBe([['person', $this->novak, ['level' => 'act', 'topic' => 'messages']]]);

    crossedWrite($this, $this->job, 'Dobrý den, druhá zpráva.');
    crossedWrite($this, $dvorakJob, 'Dobrý den, přijedeme v osm.', stopped: true);
    expect(crossedSent($this, $this->room))->toBe(['Dobrý den, první zpráva.', 'Dobrý den, druhá zpráva.'])
        ->and(crossedSent($this, $dvorakRoom))->toBe([])
        ->and(crossedCards($this))->toBe([]);
});

it('Bára psát smí, ale řemeslník vypnul dobu zpráv: karta řekne tu dohodu (#2550); jinak ne', function (bool $allowed, bool $never, ?string $expected) {
    crossedAgree($this, 'autonomy', 'company', null, ['level' => $allowed ? 'act' : 'ask', 'area' => 'messages']);
    if ($never) {
        Outbound::window($this->company, []);
    }
    $own = crossedCard($this);
    $reply = Proposals::approval($this->company, $this->room, ['type' => CustomerReplyCommand::NAME, 'input' => ['initiated_by' => InitiatedBy::Tradesman->value, 'reply' => ['text' => 'Dobrý den, přijedeme v osm.'], 'reply_to_input_id' => null]]);
    $because = array_column(crossedCards($this), 'asks_because', 'id');

    expect($because[$own] ?? null)->toBe($expected)
        // Úkon bez oblasti dohody nepovolují, u něj se Bára ptá vždy a důvod není doba zpráv.
        ->and($because[$reply] ?? null)->toBeNull();
})->with([
    'smí, ale nikdy' => [true, true, 'Ptám se, protože jsme si řekli: „Zákazníkům sama nepiš nikdy.“'],
    'smí a doba zpráv platí' => [true, false, null],
    'ptala by se i tak' => [false, true, null],
]);

it('„Schválit“ pustí jen tuhle zprávu a příště se Bára zeptá znovu se stejným důvodem', function () {
    crossedMessages($this);
    crossedWrite($this, $this->job, 'Dobrý den, první zpráva.');

    crossedApprove($this, crossedCards($this)[0]['id'])->assertOk();
    crossedWrite($this, $this->job, 'Dobrý den, druhá zpráva.');

    expect(crossedSent($this, $this->room))->toBe(['Dobrý den, první zpráva.'])
        ->and(array_column(crossedCards($this), 'asks_because'))->toBe([CROSSED_BECAUSE])
        ->and(crossedPrevailing($this))->toBe([]);
});

it('zakázka × člověk u šablony: karta řekne střet a po přijaté volbě projde další připomenutí bez karty', function () {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    crossedAgree($this, 'autonomy', 'person', $this->novak, ['level' => 'act', 'area' => 'quote_follow_ups']);
    crossedAgree($this, 'never_initiate', 'job', $this->job, ['forbids' => true]);
    QuoteFollowUps::thought($this->company, $this->job, $quote);
    $card = crossedCards($this)[0];
    $allow = ['area' => 'quote_follow_ups', 'for' => 'customer'];
    expect($card['asks_because'])->toBe('Ptám se, protože se tu kříží dvě naše dohody: „Sama nezahajuj zprávy.“ a „Ve věcech o připomínání odeslaných nabídek zákazníkům jednej sama.“')
        ->and(crossedOffered($card))->toBe([$allow]);

    crossedApprove($this, $card['id'], $allow)->assertOk();
    expect(crossedPrevailing($this))->toBe([['person', $this->novak, ['level' => 'act', 'topic' => 'quote_follow_ups']]]);

    // První odejde a další den je druhá verze nabídky, ať je co připomenout znovu.
    Outbound::dispatch('2026-11-23 10:30');
    Outbound::at('2026-11-24 10:00');
    QuoteFollowUps::secondRevision($this->company, $this->job, $this->novak, $quote);
    QuoteFollowUps::thought($this->company, $this->job, $quote);
    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount(2)
        ->and(crossedCards($this))->toBe([]);
});

it('co karta nabídne, to po přijetí tentýž další úkon pustí bez ptaní; co by nepustilo, nenabídne', function (Closure $given, string $topic, bool $crossed, array $for) {
    $given($this);
    crossedWrite($this, $this->job, 'Dobrý den, první zpráva.', $topic);
    $card = crossedCards($this)[0];
    expect(isset($card['asks_because']))->toBe($crossed)
        ->and(array_column(crossedOffered($card), 'for'))->toBe($for);
    if ($for === []) {
        return;
    }

    crossedApprove($this, $card['id'], crossedOffered($card)[0])->assertOk();
    crossedWrite($this, $this->job, 'Dobrý den, druhá zpráva.', $topic);

    expect(crossedSent($this, $this->room))->toBe(['Dobrý den, první zpráva.', 'Dobrý den, druhá zpráva.'])
        ->and(crossedCards($this))->toBe([]);
})->with([
    'zákaz firmy × Novák ve všem' => [fn ($test) => crossedMessages($test), 'messages', true, ['customer']],
    '„zeptej se“ firmy × Novák ve všem' => [function ($test): void {
        crossedAgree($test, 'autonomy', 'person', $test->novak, ['level' => 'act']);
        crossedAgree($test, 'autonomy', 'company', null, ['level' => 'ask', 'area' => 'messages']);
    }, 'messages', true, ['customer']],
    'zákaz firmy × noví zákazníci ve všem' => [function ($test): void {
        crossedAgree($test, 'autonomy', 'group', 'new', ['level' => 'act']);
        crossedAgree($test, 'never_initiate', 'company', null, ['forbids' => true, 'topic' => 'messages']);
    }, 'messages', true, ['customer']],
    // Téma určil model: „u peněz se ptej“ o zprávě nemluví jistě a volba o zprávách ho nepřebije.
    'střet a k tomu „u peněz se ptej“ přes téma' => [function ($test): void {
        crossedAgree($test, 'autonomy', 'company', null, ['level' => 'ask', 'area' => 'money']);
        crossedMessages($test);
    }, 'quote_follow_ups', true, []],
    // Nejisté téma od modelu se s dohodou o zprávách nestřetává: Bára se zeptá bez věty o střetu.
    'bez střetu: „na zprávy se ptej“ a „nabídky připomínej sama“' => [fn ($test) => crossedAgree($test, 'autonomy', 'company', null, ['level' => 'ask', 'area' => 'messages']), 'quote_follow_ups', false, ['customer', 'everyone']],
    'bez střetu: firma „na zprávy se ptej“' => [fn ($test) => crossedAgree($test, 'autonomy', 'company', null, ['level' => 'ask', 'area' => 'messages']), 'messages', false, ['customer', 'everyone']],
]);

it('vlastní text o penězích, „zprávy piš sama“ a „u peněz se ptej“: karta řekne obě dohody a jedna volba střet u zákazníka vyřeší', function () {
    crossedAgree($this, 'autonomy', 'company', null, ['level' => 'ask', 'area' => 'money']);
    crossedAgree($this, 'autonomy', 'company', null, ['level' => 'act', 'area' => 'messages']);
    crossedWrite($this, $this->job, 'Dobrý den, první zpráva.', 'money');
    $card = crossedCards($this)[0];
    expect($card['asks_because'])->toStartWith('Ptám se, protože se tu kříží dvě naše dohody: „')
        ->and($card['asks_because'])->toContain('zprávách o penězích vlastními slovy se nejdřív zeptej.“')
        ->and(crossedOffered($card))->toBe([CROSSED_CUSTOMER]);

    crossedApprove($this, $card['id'], CROSSED_CUSTOMER)->assertOk();
    crossedWrite($this, $this->job, 'Dobrý den, druhá zpráva.', 'money');

    expect(crossedSent($this, $this->room))->toBe(['Dobrý den, první zpráva.', 'Dobrý den, druhá zpráva.'])
        ->and(crossedCards($this))->toBe([]);
});

it('vlastní text o penězích jen s výchozím povolením zpráv: karta se ptá bez věty o střetu', function () {
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages'], origin: 'default'));
    crossedLater($this);
    crossedAgree($this, 'autonomy', 'company', null, ['level' => 'ask', 'area' => 'money']);
    crossedWrite($this, $this->job, 'Dobrý den, první zpráva.', 'money');

    expect(crossedCards($this))->toHaveCount(1)->and(crossedCards($this)[0])->not->toHaveKey('asks_because');
});

it('role × skupina u vlastního textu: karta zprávy řekne obě dohody', function () {
    crossedAgree($this, 'autonomy', 'group', 'new', ['level' => 'ask', 'area' => 'messages']);
    crossedAgree($this, 'autonomy', 'role', 'customer', ['level' => 'act', 'area' => 'appointments']);
    crossedWrite($this, $this->job, 'Dobrý den, první zpráva.', 'appointments');

    expect(crossedCards($this)[0]['asks_because'])->toContain('Ve věcech o termínech jednej sama.')
        ->and(crossedOffered(crossedCards($this)[0]))->toBe([CROSSED_CUSTOMER]);
});

it('„u tohoto zákazníka se příště neptat“ na kartě šablony platí i pro vlastní text s odhadnutým tématem; zákaz a jiné „zeptej se“ ho drží dál', function (Closure $also, Execution $expected) {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    crossedAgree($this, 'autonomy', 'person', $this->novak, ['level' => 'act']);
    crossedAgree($this, 'autonomy', 'company', null, ['level' => 'ask', 'area' => 'quote_follow_ups']);
    QuoteFollowUps::thought($this->company, $this->job, $quote);
    $own = fn (): Execution => Rules::decide($this->company, Rules::initiatedMessage('messages', 'quote_follow_ups', false, $this->novak))->execution;
    expect($own())->toBe(Execution::RequireApproval);
    crossedApprove($this, crossedCards($this)[0]['id'], ['area' => 'quote_follow_ups', 'for' => 'customer'])->assertOk();
    expect($own())->toBe(Execution::Allow);

    $also($this);

    expect($own())->toBe($expected);
})->with([
    'zákaz o penězích' => [fn ($test) => crossedAgree($test, 'never_initiate', 'company', null, ['forbids' => true, 'topic' => 'money']), Execution::Deny],
    '„na zprávy se ptej“ u zákazníka' => [fn ($test) => crossedAgree($test, 'autonomy', 'person', $test->novak, ['level' => 'ask', 'area' => 'messages']), Execution::RequireApproval],
    // Volba je u zákazníka a o užší věci, takže je přesnější.
    'firemní „u peněz se ptej“' => [fn ($test) => crossedAgree($test, 'autonomy', 'company', null, ['level' => 'ask', 'area' => 'money']), Execution::Allow],
    'firemní „na zprávy se ptej“' => [fn ($test) => crossedAgree($test, 'autonomy', 'company', null, ['level' => 'ask', 'area' => 'messages']), Execution::RequireApproval],
]);

it('zákaz, který mezitím přibyl, volbu vezme i ze staré karty a nic se nezapíše', function (string $scope, array $params) {
    crossedMessages($this);
    $card = crossedCard($this, topic: 'quote_follow_ups');
    expect(crossedOffered(crossedCards($this)[0]))->toBe([CROSSED_CUSTOMER]);
    crossedAgree($this, 'never_initiate', $scope, $scope === 'person' ? $this->novak : null, $params);
    expect(crossedOffered(crossedCards($this)[0]))->toBe([])
        ->and(crossedCards($this)[0])->not->toHaveKey('asks_because');

    crossedApprove($this, $card, CROSSED_CUSTOMER)->assertUnprocessable()->assertJsonPath('code', 'allow_not_offered');

    expect(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(crossedPrevailing($this))->toBe([])
        ->and(crossedSent($this, $this->room))->toBe([]);
})->with([
    'u zákazníka' => ['person', ['forbids' => true]],
    'firmy přes téma, které určil model' => ['company', ['forbids' => true, 'topic' => 'money']],
]);

it('střet u kontaktní osoby, které zpráva jde: volba u zákazníka by ho nevyřešila, tak ji karta nenabídne', function () {
    crossedMessages($this);
    $eva = People::create($this->company, 'Eva Nováková', '+420731000333');
    crossedAgree($this, 'autonomy', 'person', $eva, ['level' => 'act']);
    $input = CompanyContext::run($this->company->id, fn (): string => (string) DB::table('room_messages')->where('room_id', $this->room)->value('id'));
    CompanyActions::run($this->company, new RunStatement('update room_messages set author_person_id = ? where id = ?', [$eva, $input]));
    crossedCard($this, $input);

    $card = crossedCards($this)[0];
    expect($card['asks_because'])->toBe(CROSSED_BECAUSE)->and(crossedOffered($card))->toBe([]);
    crossedApprove($this, $card['id'], CROSSED_CUSTOMER)->assertUnprocessable()->assertJsonPath('code', 'allow_not_offered');
});

it('„Příště se neptat u nikoho“ střet nemá a poslané ho karta odmítne', function () {
    crossedMessages($this);
    $card = crossedCard($this);

    crossedApprove($this, $card, ['area' => 'messages', 'for' => 'everyone'])->assertUnprocessable()->assertJsonPath('code', 'allow_not_offered');

    expect(crossedPrevailing($this))->toBe([])->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending);
});

it('zastaralá karta, jejíž střet mezitím zmizel: povolený úkon se jen potvrdí, u „zeptej se“ vznikne běžná dohoda bez přednosti', function (bool $ask) {
    [$ban, $act] = crossedMessages($this);
    $card = crossedCard($this);
    expect(crossedCards($this)[0]['asks_because'])->toBe(CROSSED_BECAUSE);
    expect(CompanyActions::run($this->company, new EndRule($ban), actor: Rules::tradesman($this->company))->ok())->toBeTrue();
    crossedLater($this);
    if ($ask) {
        expect(CompanyActions::run($this->company, new EndRule($act), actor: Rules::tradesman($this->company))->ok())->toBeTrue();
        crossedLater($this);
        crossedAgree($this, 'autonomy', 'company', null, ['level' => 'ask', 'area' => 'messages']);
    }
    $rules = fn (): array => CompanyContext::run($this->company->id, fn (): array => array_map(fn (RuleInEffect $rule): array => [$rule->scopeType, $rule->params, $rule->settles !== []], app(RulesInEffect::class)->onScope('autonomy', 'person', $this->novak)));
    $before = $rules();
    expect(crossedCards($this)[0])->not->toHaveKey('asks_because');

    crossedApprove($this, $card, CROSSED_CUSTOMER)->assertOk();

    expect(crossedSent($this, $this->room))->toHaveCount(1)
        ->and($rules())->toBe($ask ? [['person', ['level' => 'act', 'topic' => 'messages'], false]] : $before);
})->with(['povoleno' => [false], '„zeptej se“' => [true]]);

it('dvě karty potvrzené zároveň s touž volbou: projdou obě a dohoda s předností je jedna', function () {
    crossedMessages($this);
    $cards = [crossedCard($this), crossedCard($this)];
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Zámek rozsahu dohody pustí obě odpovědi až k zápisu a tam je zastaví.
        $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key('rule_scope', implode(':', [$this->company->id, 'autonomy', 'person', $this->novak]))]);
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'crossed_card_test'");
            $result = Tests\Support\Proposals::answer(Tests\Support\Companies::find($argv[1]), $argv[2], $argv[3], ['decision' => 'approve', 'send_at' => 'now', 'allow' => ['area' => 'messages', 'for' => 'customer']]);
            echo json_encode([$result->outcome->value, $result->data['code'] ?? null]);
            PHP;
        foreach ($cards as $card) {
            $processes[] = AppProcess::start($script, [$this->company->id, $this->member, $card]);
        }
        AppProcess::waitUntilBlocked('crossed_card_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    foreach ($processes as $process) {
        $process->wait();
        expect(json_decode($process->getOutput(), true))->toBe(['ok', null], AppProcess::output($process));
    }

    // Procesy píší skutečným časem, ne časem testu.
    Outbound::resetClock();
    expect(crossedPrevailing($this))->toHaveCount(1);
});

it('karta „jen tuhle jednu zprávu“ proti zákazu o střetu nemluví a trvalou volbu nemá, ani když se dohody mezitím zkříží', function (bool $crossed) {
    $ban = $crossed ? crossedMessages($this)[0] : crossedAgree($this, 'never_initiate', 'person', $this->novak, ['forbids' => true, 'topic' => 'messages']);
    $id = crossedCard($this, released: $ban);
    $card = array_find(crossedCards($this), fn (array $card): bool => $card['id'] === $id);

    expect($card)->not->toHaveKey('asks_because')
        ->and(array_filter(crossedOffered($card)))->toBe([])
        ->and(crossedApprove($this, $id, CROSSED_CUSTOMER)->status())->toBe(422);

    crossedApprove($this, $id)->assertOk();
    expect(crossedConsents($this))->toBe(['member_exception'])
        ->and(crossedPrevailing($this))->toBe([]);
})->with(['jen zákaz' => [false], 'zákaz se kříží s povolením' => [true]]);

it('karta ze střetu nese jen běžný souhlas, ne výjimku ze zákazů', function (?array $allow) {
    crossedMessages($this);
    crossedApprove($this, crossedCard($this), $allow)->assertOk();

    expect(crossedConsents($this))->toBe(['member']);
})->with(['„Schválit“' => [null], '„příště se neptat“' => [CROSSED_CUSTOMER]]);

it('platí poslední slovo: zákaz řečený až po volbě se s ní zase střetne a Bára se zeptá; starší zákaz dál nedrží', function (Closure $later) {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    crossedAgree($this, 'autonomy', 'person', $this->novak, ['level' => 'act', 'area' => 'quote_follow_ups']);
    $ban = crossedAgree($this, 'never_initiate', 'job', $this->job, ['forbids' => true]);
    QuoteFollowUps::thought($this->company, $this->job, $quote);
    $allow = ['area' => 'quote_follow_ups', 'for' => 'customer'];
    crossedApprove($this, crossedCards($this)[0]['id'], $allow)->assertOk();
    Outbound::dispatch('2026-11-23 10:30');
    Outbound::at('2026-11-24 10:00');

    [$job, $quote] = $later($this, $ban, $quote);
    QuoteFollowUps::thought($this->company, $job, $quote);
    $cards = crossedCards($this);
    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount(1)
        ->and(array_column($cards, 'asks_because'))->toBe(['Ptám se, protože se tu kříží dvě naše dohody: „Sama nezahajuj zprávy.“ a „Ve věcech o připomínání odeslaných nabídek zákazníkům jednej sama.“'])
        ->and(crossedOffered($cards[0]))->toBe([$allow]);

    // Nová volba je zase poslední slovo.
    Outbound::at('2026-11-24 10:20');
    $this->withToken($this->token)->postJson("/api/companies/{$this->company->id}/proposals/{$cards[0]['id']}/answer", ['answer' => ['decision' => 'approve', 'allow' => $allow]], IdempotencyKey::header())->assertOk();
    Turns::drainEvents();
    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount(2)
        ->and(crossedPrevailing($this))->toHaveCount(1)
        // Druhá volba tutéž dohodu nahradila; co řemeslník řekl u první zakázky, platí dál.
        ->and(Rules::decide($this->company, Rules::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, $this->novak, jobId: $this->job))->allowed())->toBeTrue();
})->with([
    'na téže zakázce' => [function ($test, string $ban, string $quote): array {
        QuoteFollowUps::secondRevision($test->company, $test->job, $test->novak, $quote);
        expect(CompanyActions::run($test->company, new EndRule($ban), actor: Rules::tradesman($test->company))->ok())->toBeTrue();
        Outbound::at('2026-11-24 10:05');
        Rules::id(Rules::agree($test->company, 'never_initiate', 'job', $test->job, Rules::COMPOSED, ['forbids' => true]));

        return [$test->job, $quote];
    }],
    'na zakázce založené až po volbě' => [function ($test): array {
        $job = Jobs::create($test->company, $test->novak, 'Schody');
        $quote = QuoteFollowUps::quote($test->company, $job, $test->novak);
        Outbound::at('2026-11-24 10:05');
        Rules::id(Rules::agree($test->company, 'never_initiate', 'job', $job, Rules::COMPOSED, ['forbids' => true]));

        return [$job, $quote];
    }],
]);

it('firemní zákaz řečený po volbě: v téže oblasti platí dál přesnější dohoda u Nováka, v užší je to střet a Bára se zeptá', function (string $topic, int $sent) {
    crossedMessages($this);
    crossedApprove($this, crossedCard($this), CROSSED_CUSTOMER)->assertOk();
    $ban = array_find(CompanyContext::run($this->company->id, fn (): array => app(RulesInEffect::class)->everything()), fn (RuleInEffect $rule): bool => $rule->kind === 'never_initiate');
    expect(CompanyActions::run($this->company, new EndRule((string) $ban?->versionId), actor: Rules::tradesman($this->company))->ok())->toBeTrue();
    crossedLater($this);
    crossedAgree($this, 'never_initiate', 'company', null, ['forbids' => true, 'topic' => $topic]);

    crossedWrite($this, $this->job, 'Dobrý den, další zpráva.', $topic);

    expect(crossedSent($this, $this->room))->toHaveCount($sent)
        ->and(array_map(fn (array $card): bool => isset($card['asks_because']), crossedCards($this)))->toBe($sent === 2 ? [] : [true]);
})->with(['táž oblast' => ['messages', 2], 'užší oblast' => ['message_receipts', 1]]);

it('sloučení lidí vyřešený střet nepřenese: řemeslník ho řekl o jiné dvojici dohod, Bára se zeptá znovu', function () {
    crossedMessages($this);
    crossedApprove($this, crossedCard($this), CROSSED_CUSTOMER)->assertOk();
    $into = People::create($this->company, 'Jan Novák', '+420602333444');

    expect(CompanyActions::run($this->company, new MergePersons($this->novak, $into), actor: Rules::tradesman($this->company))->ok())->toBeTrue()
        ->and(crossedPrevailing($this))->toBe([]);
});

it('Bára přednost nastavit nemůže: nástroj ji nenabízí a příkaz karty s ní odmítne', function () {
    $schema = CompanyContext::run($this->company->id, fn (): string => app(ProposeRuleTool::class)->definition()->parametersSchema);
    $input = ['kind' => 'autonomy', 'scope_type' => 'person', 'scope_id' => $this->novak, 'sentence' => 'Novákovi piš sama.', 'params' => ['level' => 'act', 'area' => 'messages']];
    $subject = new SubjectRef('room', $this->room);
    $command = app(AgreeRuleCommand::class);
    $validate = fn (array $extra): mixed => CompanyContext::run($this->company->id, fn () => $command->validate([...$input, ...$extra], $subject));

    expect($schema)->not->toContain('settle');
    $validate([]);
    expect(fn () => $validate(['settles' => [(string) Str::uuid7()]]))->toThrow(Rejection::class)
        ->and(fn () => $validate(['params' => [...$input['params'], 'settles' => [(string) Str::uuid7()]]]))->toThrow(Rejection::class);
});

it('jiná firma: přednost z volby ani dohody se jí netýkají', function () {
    crossedMessages($this);
    $foreign = Companies::create('Cizí firma');
    $person = People::create($foreign, 'Jan Novák', '+420777123456');
    $room = (string) Rooms::sms($foreign, '+420777123456', 'Dobrý den.')->roomId;
    Rules::id(Rules::agree($foreign, 'autonomy', 'person', $person, Rules::COMPOSED, ['level' => 'act']));
    $call = CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => 'Dobrý den.', 'topic' => 'messages'], null, OwnTextReply::NAME);
    $theirs = Proposals::approval($foreign, $room, ['type' => $call->name, 'input' => $call->input]);

    crossedApprove($this, $theirs, CROSSED_CUSTOMER)->assertNotFound();
    crossedApprove($this, crossedCard($this), CROSSED_CUSTOMER)->assertOk();

    expect(CompanyContext::run($foreign->id, fn (): array => array_map(fn (RuleInEffect $rule): bool => $rule->settles !== [], app(RulesInEffect::class)->everything())))->toBe([false])
        ->and(CompanyContext::run($foreign->id, fn (): ?ProposalStatus => Proposal::query()->find($theirs)?->status))->toBe(ProposalStatus::Pending);
});
