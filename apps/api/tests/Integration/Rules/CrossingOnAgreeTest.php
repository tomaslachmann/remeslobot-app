<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;
use Tests\Support\Signatures\DeviceKey;

/*
 * Bára řekne střet dvou dohod hned, když druhá vzniká (#2470; zakladatel 29. 12. 2026: „Jednat, nebo se ptát
 * (Recommended)“): karta nové dohody, jak ji dostane telefon, odpověď a další úkon Báry.
 *
 * | situace | výsledek |
 * |---|---|
 * | firma „běžné zprávy sama nepiš“, řemeslník řekne u Novákové „ve všem jednej sama“ | karta řekne střet, volby act / ask / zamítnout |
 * | … „Jednej sama“ | nová dohoda má přednost, další zpráva odejde bez karty |
 * | … „Ptej se dál“ | dohoda bez přednosti, další zpráva čeká na kartě |
 * | … zamítnuto nebo bez odpovědi | nic se nezapíše |
 * | táž dvojice v opačném pořadí (nový je zákaz nebo „zeptej se“) | „Jednej sama“ dá přednost dřívějšímu povolení i nad novou dohodou |
 * | zakázka × člověk, skupina × firma | totéž bez zvláštního kódu |
 * | přesnější dohoda, nahrazovaná, výchozí dohoda firmy, jiná firma | karta mlčí |
 * | stará karta: střet přibyl, změnil se, zmizel | odmítnuto, odmítnuto, potvrdí se bez přednosti |
 * | odpověď větou v rozhovoru | nejde, volbu dá jen řemeslník na kartě |
 */

uses(CleanDatabase::class);

const AGREE_CROSSING = 'Tohle se kříží s naší dohodou „%s“ Mám v tom jednat sama, nebo se ptát dál?';

const AGREE_BAN = ['kind' => 'never_initiate', 'params' => ['forbids' => true, 'topic' => 'messages'], 'sentence' => 'Běžné zprávy zákazníkům sama nepiš.'];

const AGREE_ASK = ['kind' => 'autonomy', 'params' => ['level' => 'ask', 'area' => 'messages'], 'sentence' => 'U běžných zpráv se nejdřív zeptej.'];

const AGREE_ACT = ['kind' => 'autonomy', 'params' => ['level' => 'act'], 'sentence' => 'Ve všem jednej sama.'];

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    Proposals::registerTestModules();
    $this->clock = 0;
    agreeLater($this);
    ['token' => $this->token, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::create('Hájek podlahy');
    Companies::addMember($this->company, $user);
    $this->scene = Appointments::scene($this->company, workerId: $user->id);
    $this->novak = $this->scene->customerId;
    $this->room = CompanyContext::run($this->company->id, fn (): string => (string) DB::table('rooms')->value('id'));
    $this->key = DeviceKey::registeredFor($this->scene->workerId);
    Turns::drainEvents();
    agreeLater($this);
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Další zápis je až po předchozím, ať je dohoda novější. */
function agreeLater(mixed $test): void
{
    Outbound::at(sprintf('2026-11-23 10:%02d', $test->clock++));
}

/** Platná dohoda `$agreement` na rozsahu. @param array{kind: string, params: array<string, mixed>} $agreement */
function agreeEarlier(mixed $test, array $agreement, string $scope, ?string $id = null, string $origin = 'sentence'): string
{
    $rule = Rules::id(Rules::agree($test->company, $agreement['kind'], $scope, $id, Rules::COMPOSED, $agreement['params'], origin: $origin));
    agreeLater($test);

    return $rule;
}

/** Karta dohody `$agreement`, na kterou řemeslník ještě neodpověděl. @param array{kind: string, params: array<string, mixed>, sentence: string} $agreement */
function agreeCard(mixed $test, array $agreement, string $scope, ?string $id = null, ?string $supersedes = null): string
{
    return Proposals::approval($test->company, $test->room, ['type' => AgreeRuleCommand::NAME, 'input' => [
        ...$agreement, 'scope_type' => $scope, ...($id === null ? [] : ['scope_id' => $id]), ...($supersedes === null ? [] : ['supersedes' => $supersedes]),
    ]], text: null);
}

/** Karta, jak ji dostane telefon. @return array<string, mixed> */
function agreeShown(mixed $test, string $card): array
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company->id}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');

    return array_find($list->json('proposals'), fn (array $shown): bool => $shown['id'] === $card) ?? throw new LogicException('Karta ve výpisu není.');
}

/** @return list<array<string, string>> odpovědi karty se střetem s dohodou `$with` */
function agreeChoices(string $with): array
{
    return [['decision' => 'approve', 'crossing' => 'act', 'crosses' => $with], ['decision' => 'approve', 'crossing' => 'ask', 'crosses' => $with], ['decision' => 'decline']];
}

/** Odpověď z telefonu, souhlas podepsaný; vrátí důvod odmítnutí. @param array<string, string> $answer */
function agreeAnswer(mixed $test, string $card, array $answer): ?string
{
    agreeLater($test);
    $hash = Proposals::load($test->company, $card)->payload_hash;
    $signed = new DeviceSignature($hash, $test->key->sign(ProposalSignature::message($test->company->id, $card, $hash, $answer)));
    $result = Proposals::answer($test->company, $test->scene->workerId, $card, $answer, $answer['decision'] === 'approve' ? $signed : null);
    Turns::drainEvents();
    agreeLater($test);

    return $result->ok() ? null : $result->rejectionCode('');
}

/** Bára při myšlení nad zakázkou píše zákazníkovi vlastními slovy; vrátí, jestli zpráva odešla bez karty. */
function agreeWrites(mixed $test, ?string $job = null): bool
{
    agreeLater($test);
    $job ??= $test->scene->jobId;
    $before = TradesmanTurns::outbound($test->company);
    CompanyActions::run($test->company, new RecordCue('job', $job, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $test->company->timezone->localDate(now())));
    FakeModel::swap([Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Dobrý den, přijedeme v osm.', 'topic' => 'messages'], id: 'call_write'), ReplyTurns::checkPasses(), ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($test->company->id, 'job', $job, AssistantMode::Watcher);

    return TradesmanTurns::outbound($test->company) > $before;
}

/** Platné dohody: druh, rozsah a přednost. @return list<array{string, ?string, bool}> */
function agreeInForce(mixed $test): array
{
    $rules = array_map(fn (RuleInEffect $rule): array => [$rule->kind, $rule->scopeType, $rule->prevails], CompanyContext::run($test->company->id, fn (): array => app(RulesInEffect::class)->everything()));
    sort($rules);

    return $rules;
}

it('celá cesta: řemeslník řekne větu, karta dohody řekne střet a jeho volba rozhodne o další zprávě Báry', function (string $choice, bool $sent) {
    $ban = agreeEarlier($this, AGREE_BAN, 'company');
    TradesmanTurns::ask($this->scene, 'U Novákové ve všem jednej sama.', [
        Reply::withToolCall(ProposeRuleTool::NAME, ['about_price_or_discount' => false, 'kind' => 'autonomy', 'sentence' => 'U Novákové ve všem jednej sama.', 'scope' => 'person', 'scope_id' => Rules::knownPerson($this->novak), 'params' => ['level' => 'act']], id: 'call_rule'),
        Reply::withText('Potvrď to na kartě.'),
    ]);
    Turns::drainEvents();
    $card = CompanyContext::run($this->company->id, fn (): string => Proposal::query()->where('type', 'approval')->sole()->id);
    $shown = agreeShown($this, $card);

    expect($shown['payload']['text'])->toStartWith('Mám se tím řídit? „Ve všem jednej sama.“ Platí pro: ')
        ->and($shown['asks_because'])->toBe('Tohle se kříží s naší dohodou „Běžné zprávy zákazníkům sama nepiš.“ Mám v tom jednat sama, nebo se ptát dál?')
        ->and($shown['answer_options'])->toBe(agreeChoices($ban))
        ->and(agreeInForce($this))->toBe([['never_initiate', 'company', false]]);

    expect(agreeAnswer($this, $card, ['decision' => 'approve', 'crossing' => $choice, 'crosses' => $ban]))->toBeNull()
        ->and(agreeInForce($this))->toBe([['autonomy', 'person', $sent], ['never_initiate', 'company', false]])
        ->and(agreeWrites($this))->toBe($sent);
})->with(['„Jednej sama“' => ['act', true], '„Ptej se dál“' => ['ask', false]]);

it('„Zamítnout“ nezapíše nic', function () {
    agreeEarlier($this, AGREE_BAN, 'company');

    expect(agreeAnswer($this, agreeCard($this, AGREE_ACT, 'person', $this->novak), ['decision' => 'decline']))->toBeNull()
        ->and(agreeInForce($this))->toBe([['never_initiate', 'company', false]]);
});

it('nová dohoda omezuje: „Jednej sama“ dá přednost dřívějšímu povolení i nad ní, „Ptej se dál“ ne', function (array $new, string $choice, bool $sent) {
    $act = agreeEarlier($this, AGREE_ACT, 'person', $this->novak);
    $signedBy = Rules::stored($this->company, $act)['signed_key_fingerprint'];
    $card = agreeCard($this, $new, 'company');
    $shown = agreeShown($this, $card);
    expect($shown['asks_because'])->toBe(sprintf(AGREE_CROSSING, 'Ve všem jednej sama.'))
        ->and($shown['answer_options'])->toBe(agreeChoices($act));

    expect(agreeAnswer($this, $card, ['decision' => 'approve', 'crossing' => $choice, 'crosses' => $act]))->toBeNull();
    $grant = Rules::inEffect($this->company, 'autonomy', Rules::customer($this->novak));

    expect(agreeWrites($this))->toBe($sent)
        ->and([$grant?->scopeType, $grant?->params, $grant?->prevails])->toBe(['person', ['level' => 'act'], $sent])
        ->and($signedBy)->not->toBeNull()
        ->and(Rules::stored($this->company, (string) $grant?->versionId)['signed_key_fingerprint'])->toBe($signedBy)
        ->and(Rules::stored($this->company, (string) $grant?->versionId)['supersedes_id'])->toBe($sent ? $act : null);
})->with([
    'zákaz' => [AGREE_BAN], '„zeptej se“' => [AGREE_ASK],
])->with(['„Jednej sama“' => ['act', true], '„Ptej se dál“' => ['ask', false]]);

it('přednost dřívějšího povolení platí jen u něj: jinému zákazníkovi drží nový zákaz', function () {
    $act = agreeEarlier($this, AGREE_ACT, 'person', $this->novak);
    $other = $this->scene->otherCustomer();
    agreeAnswer($this, agreeCard($this, AGREE_BAN, 'company'), ['decision' => 'approve', 'crossing' => 'act', 'crosses' => $act]);

    $denied = fn (string $person): bool => Rules::ban($this->company, $person, 'messages') !== null;
    expect([$denied($this->novak), $denied($other->customerId)])->toBe([false, true]);
});

it('zakázka × člověk: zákaz všech zpráv na zakázce proti povolení jedné oblasti u člověka', function () {
    $receipts = ['kind' => 'autonomy', 'params' => ['level' => 'act', 'area' => 'appointments'], 'sentence' => 'Termíny vyřizuj sama.'];
    $act = agreeEarlier($this, $receipts, 'person', $this->novak);
    $card = agreeCard($this, ['kind' => 'never_initiate', 'params' => ['forbids' => true], 'sentence' => 'Sama nezahajuj zprávy.'], 'job', $this->scene->jobId);
    expect(agreeShown($this, $card)['answer_options'])->toBe(agreeChoices($act));

    agreeAnswer($this, $card, ['decision' => 'approve', 'crossing' => 'act', 'crosses' => $act]);

    $about = fn (string $area): bool => Rules::decide($this->company, Rules::initiatedMessage($area, $area, true, $this->novak, jobId: $this->scene->jobId))->allowed();
    // Přednost má povolení termínů; ostatní zprávy na zakázce drží zákaz.
    expect([$about('appointments'), $about('messages')])->toBe([true, false]);
});

it('skupina × firma: povolení pro nové zákazníky proti zákazu firmy', function () {
    $ban = agreeEarlier($this, AGREE_BAN, 'company');
    $card = agreeCard($this, AGREE_ACT, 'group', 'new');

    expect(agreeShown($this, $card)['answer_options'])->toBe(agreeChoices($ban))
        ->and(agreeAnswer($this, $card, ['decision' => 'approve', 'crossing' => 'act', 'crosses' => $ban]))->toBeNull()
        ->and(agreeInForce($this))->toBe([['autonomy', 'group', true], ['never_initiate', 'company', false]]);
});

it('povolení peněz chce podpis a karta s ním počítá: střet se zákazem zpráv o penězích řekne', function () {
    $ban = agreeEarlier($this, ['kind' => 'never_initiate', 'params' => ['forbids' => true, 'topic' => 'money']], 'company');
    // Nabídky už u něj rozhoduje přesnější dohoda: zbývají peníze samy, kde povolení bez podpisu neplatí.
    agreeEarlier($this, ['kind' => 'autonomy', 'params' => ['level' => 'act', 'area' => 'quote_follow_ups']], 'person', $this->novak);
    $card = agreeCard($this, AGREE_ACT, 'person', $this->novak);

    expect(agreeShown($this, $card)['answer_options'] ?? null)->toBe(agreeChoices($ban))
        ->and(agreeAnswer($this, $card, ['decision' => 'approve', 'crossing' => 'act', 'crosses' => $ban]))->toBeNull()
        ->and(Rules::ban($this->company, $this->novak, 'money'))->toBeNull();
});

it('bez střetu je karta jako dřív: prosté schválení a zamítnutí', function (Closure $given) {
    $shown = agreeShown($this, $given($this));

    expect($shown)->not->toHaveKey('asks_because')
        ->and($shown['answer_options'])->toBe([['decision' => 'approve'], ['decision' => 'decline']]);
})->with([
    'žádná jiná dohoda' => [fn ($test) => agreeCard($test, AGREE_ACT, 'person', $test->novak)],
    'povolení je přesnější než zákaz firmy' => [function ($test): string {
        agreeEarlier($test, AGREE_BAN, 'company');

        return agreeCard($test, ['kind' => 'autonomy', 'params' => ['level' => 'act', 'area' => 'messages'], 'sentence' => 'Běžné zprávy piš sama.'], 'person', $test->novak);
    }],
    'zákaz je přesnější než povolení firmy' => [function ($test): string {
        agreeEarlier($test, AGREE_ACT, 'company');

        return agreeCard($test, AGREE_BAN, 'person', $test->novak);
    }],
    'týž rozsah: poslední slovo' => [function ($test): string {
        agreeEarlier($test, AGREE_BAN, 'person', $test->novak);

        return agreeCard($test, AGREE_ACT, 'person', $test->novak);
    }],
    'dohoda, kterou nová nahrazuje' => [function ($test): string {
        $old = agreeEarlier($test, AGREE_ACT, 'person', $test->novak);
        agreeEarlier($test, AGREE_BAN, 'company');

        return agreeCard($test, ['kind' => 'autonomy', 'params' => ['level' => 'ask'], 'sentence' => 'Ve všem se nejdřív zeptej.'], 'person', $test->novak, supersedes: $old);
    }],
    'výchozí dohoda firmy, kterou řemeslník neřekl' => [function ($test): string {
        agreeEarlier($test, ['kind' => 'autonomy', 'params' => ['level' => 'ask', 'area' => 'papers']], 'company', origin: 'default');

        return agreeCard($test, AGREE_ACT, 'person', $test->novak);
    }],
    'dvě omezení, žádné povolení' => [function ($test): string {
        agreeEarlier($test, AGREE_BAN, 'company');

        return agreeCard($test, ['kind' => 'autonomy', 'params' => ['level' => 'ask'], 'sentence' => 'Ve všem se nejdřív zeptej.'], 'person', $test->novak);
    }],
    'přednost by nepomohla: zrušení zákazu samo zprávu o penězích nepovolí' => [function ($test): string {
        agreeEarlier($test, ['kind' => 'never_initiate', 'params' => ['forbids' => true, 'topic' => 'money']], 'company');

        return agreeCard($test, ['kind' => 'never_initiate', 'params' => ['forbids' => false], 'sentence' => 'Psát můžeš.'], 'person', $test->novak);
    }],
    'dohoda jiné firmy' => [function ($test): string {
        $foreign = Companies::create('Cizí firma');
        Rules::id(Rules::agree($foreign, 'never_initiate', 'company', null, Rules::COMPOSED, AGREE_BAN['params']));

        return agreeCard($test, AGREE_ACT, 'person', $test->novak);
    }],
]);

it('scénář 46 DNES: „na zprávy se ptej“ a „termíny vyřizuj sama“ se podle přesnosti nekříží, karta mlčí a vlastní zpráva o termínu jde na kartu', function () {
    // Téma vlastní zprávy určil model, proto ji povolení termínů pustit nesmí (ADR 0051, invariant 3), ani s předností.
    agreeEarlier($this, AGREE_ASK, 'company');
    $card = agreeCard($this, ['kind' => 'autonomy', 'params' => ['level' => 'act', 'area' => 'appointments'], 'sentence' => 'Termíny vyřizuj sama.'], 'company');
    expect(agreeShown($this, $card))->not->toHaveKey('asks_because');

    expect(agreeAnswer($this, $card, ['decision' => 'approve']))->toBeNull();

    $own = Rules::initiatedMessage('messages', 'appointments', false, $this->novak);
    expect([Rules::decide($this->company, $own)->allowed(), Rules::decide($this->company, Rules::ofArea('appointments', $this->novak))->allowed()])->toBe([false, true]);
});

it('nahrazená dohoda s předností nová slova nekryje: karta střet řekne', function () {
    $ban = agreeEarlier($this, AGREE_BAN, 'company');
    agreeAnswer($this, agreeCard($this, AGREE_ACT, 'person', $this->novak), ['decision' => 'approve', 'crossing' => 'act', 'crosses' => $ban]);
    $old = (string) Rules::inEffect($this->company, 'autonomy', Rules::customer($this->novak))?->versionId;

    expect(agreeShown($this, agreeCard($this, AGREE_ACT, 'person', $this->novak, supersedes: $old))['answer_options'])->toBe(agreeChoices($ban));
});

it('stará karta: odpověď na jiný střet, než jaký teď je, se odmítne a nic se nezapíše', function (Closure $meanwhile) {
    $card = agreeCard($this, AGREE_ACT, 'person', $this->novak);
    $answer = $meanwhile($this);
    $before = agreeInForce($this);

    expect(agreeAnswer($this, $card, $answer))->toBe('rule_crossing_changed')
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(agreeInForce($this))->toBe($before);
})->with([
    'střet přibyl, karta nabízela jen „Schválit“' => [function ($test): array {
        agreeEarlier($test, AGREE_BAN, 'company');

        return ['decision' => 'approve'];
    }],
    'zákaz se mezitím nahradil „zeptej se“' => [function ($test): array {
        $ban = agreeEarlier($test, AGREE_BAN, 'company');
        CompanyActions::run($test->company, new EndRule($ban), actor: Rules::tradesman($test->company));
        agreeLater($test);
        agreeEarlier($test, AGREE_ASK, 'company');

        return ['decision' => 'approve', 'crossing' => 'act', 'crosses' => $ban];
    }],
]);

it('stará karta: střet mezitím zmizel, dohoda se potvrdí bez přednosti', function () {
    $ban = agreeEarlier($this, AGREE_BAN, 'company');
    $card = agreeCard($this, AGREE_ACT, 'person', $this->novak);
    CompanyActions::run($this->company, new EndRule($ban), actor: Rules::tradesman($this->company));

    expect(agreeAnswer($this, $card, ['decision' => 'approve', 'crossing' => 'act', 'crosses' => $ban]))->toBeNull()
        ->and(agreeInForce($this))->toBe([['autonomy', 'person', false]]);
});

it('volbu karta přijme jen celou, jen se souhlasem a jen u dohody', function (array $answer, bool $otherCommand) {
    $ban = agreeEarlier($this, AGREE_BAN, 'company');
    $card = $otherCommand ? Proposals::approval($this->company, $this->room) : agreeCard($this, AGREE_ACT, 'person', $this->novak);

    expect(agreeAnswer($this, $card, array_map(fn (string $value): string => $value === '{with}' ? $ban : $value, $answer)))->toBe('invalid_answer');
})->with([
    'bez dohody' => [['decision' => 'approve', 'crossing' => 'act'], false],
    'jiná volba' => [['decision' => 'approve', 'crossing' => 'both', 'crosses' => '{with}'], false],
    'dohoda není ID' => [['decision' => 'approve', 'crossing' => 'act', 'crosses' => 'zákaz'], false],
    'se zamítnutím' => [['decision' => 'decline', 'crossing' => 'act', 'crosses' => '{with}'], false],
    'jiný příkaz' => [['decision' => 'approve', 'crossing' => 'act', 'crosses' => '{with}'], true],
]);

it('Bára za řemeslníka na střet neodpoví: karta větou nejde a volby model nedostane', function () {
    $answers = fn (string $card): ?array => CompanyContext::run($this->company->id, fn (): ?array => app(ProposalTypes::class)->sentenceAnswersOf(Proposal::query()->findOrFail($card))?->choices);
    $card = agreeCard($this, AGREE_ACT, 'person', $this->novak);
    expect($answers($card))->toBe([['decision' => 'approve'], ['decision' => 'decline']]);

    agreeEarlier($this, AGREE_BAN, 'company');

    expect($answers($card))->toBeNull();
});

it('výpis čte platné dohody jednou, ať čeká karet dohod kolikkoli', function () {
    agreeEarlier($this, AGREE_BAN, 'company');
    $reads = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        agreeShown($this, agreeCard($this, AGREE_ACT, 'person', $this->novak));
        DB::flushQueryLog();
        $this->withToken($this->token)->getJson("/api/companies/{$this->company->id}/proposals")->assertOk();
        DB::disableQueryLog();

        return count(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query): bool => str_contains($query, 'from rule_versions')));
    };

    expect($reads())->toBe($reads());
});

it('dvě nové dohody zároveň proti témuž povolení: přednost nad druhou, kterou karta neukázala, povolení nedostane', function () {
    $act = agreeEarlier($this, AGREE_ACT, 'person', $this->novak);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key('rule_scope', implode(':', [$this->company->id, 'autonomy', 'person', $this->novak]))]);
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'crossing_agree_test'");
            $company = Tests\Support\Companies::find($argv[1]);
            $rule = new App\Domain\Rules\Actions\AgreeRule('never_initiate', 'company', null, '-', 'sentence', ['forbids' => true, 'topic' => $argv[2]], crosses: $argv[3]);
            $result = Tests\Support\CompanyActions::run($company, $rule, actor: Tests\Support\Rules::tradesman($company));
            echo json_encode($result->ok() ? 'ok' : $result->rejectionCode(''));
            PHP;
        foreach (['messages', 'appointments'] as $topic) {
            $processes[] = AppProcess::start($script, [$this->company->id, $topic, $act]);
        }
        AppProcess::waitUntilBlocked('crossing_agree_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    $said = array_map(function ($process): mixed {
        $process->wait();

        return json_decode($process->getOutput(), true) ?? AppProcess::output($process);
    }, $processes);
    sort($said);
    // Procesy píší skutečným časem, ne časem testu.
    Outbound::resetClock();

    expect($said)->toBe(['ok', 'rule_crossing_changed'])
        ->and(agreeInForce($this))->toBe([['autonomy', 'person', true], ['never_initiate', 'company', false]]);
});
