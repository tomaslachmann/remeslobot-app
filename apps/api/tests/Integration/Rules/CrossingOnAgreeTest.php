<?php

use App\Domain\Actions\Result;
use App\Domain\Actions\Targets\Certainty;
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
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;
use Tests\Support\Rules\AgreementCards;
use Tests\Support\Signatures\DeviceKey;

/*
 * Bára řekne střet dvou dohod hned, když druhá vzniká (#2470; zakladatel 29. 12. 2026: „Jednat, nebo se ptát
 * (Recommended)“): karta nové dohody, jak ji dostane telefon, odpověď a další úkon Báry.
 *
 * | situace | výsledek |
 * |---|---|
 * | firma „běžné zprávy sama nepiš“, řemeslník řekne u Novákové „ve všem jednej sama“ | karta řekne střet, volby act / ask / zamítnout |
 * | … „Jednej sama“ | ve střetu s tou jednou dohodou platí povolení, další zpráva odejde bez karty |
 * | … „Ptej se dál“ | další zpráva čeká na kartě |
 * | … zamítnuto nebo bez odpovědi | nic se nezapíše |
 * | táž dvojice v opačném pořadí (nový je zákaz nebo „zeptej se“) | totéž; dřívější povolení zůstane, jak je |
 * | „nabídky připomínej sama“, potom „o penězích nepiš“ (#2548) | střet i na témž rozsahu; „Jednej sama“ nechá připomínky, ostatní peníze zákaz drží |
 * | „na zprávy se ptej“ × „termíny vyřizuj sama“, obě pořadí (scénář 46) | „Jednej sama“ platí i pro vlastní text, jehož téma určil model; každý zákaz ho drží dál |
 * | další dohoda, kterou karta nejmenovala (širší zákaz, pozdější zákaz) | Bára se u ní ptá dál |
 * | zakázka × člověk, skupina × firma | totéž bez zvláštního kódu |
 * | přesnější dohoda, nahrazovaná, výchozí dohoda firmy, jiná firma | karta mlčí |
 * | stará karta: střet přibyl, změnil se, zmizel | odmítnuto, odmítnuto, potvrdí se |
 * | starší aplikace, která volbu nezná | její jediné „Schválit“ pošle první odpověď, a to je „Ptej se dál“ |
 * | odpověď větou v rozhovoru | nejde, volbu dá jen řemeslník na kartě |
 */

uses(CleanDatabase::class);

const AGREE_CROSSING = 'Máme ale domluveno, že %s. Mám %s jednat sama, nebo se ptát dál?';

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

/** @return list<array<string, mixed>> odpovědi karty se střetem s dohodou `$with` */
function agreeChoices(string $with): array
{
    $settled = fn (string $decision): array => ['decision' => 'approve', 'crossings' => [['between' => ['0', $with], 'decision' => $decision]]];

    return [$settled('ask'), $settled('act'), ['decision' => 'decline']];
}

/** Odpověď z telefonu, souhlas podepsaný; vrátí důvod odmítnutí. @param array<string, mixed> $answer */
function agreeAnswer(mixed $test, string $card, array $answer): ?string
{
    agreeLater($test);
    $hash = Proposals::load($test->company, $card)->payload_hash;
    $signed = new DeviceSignature($hash, $test->key->sign(ProposalSignature::message($test->company->id, $card, $hash, $answer)));
    $result = agreeResult($test, $card, $answer, $signed);
    Turns::drainEvents();
    agreeLater($test);

    return $result->ok() ? null : $result->rejectionCode('');
}

/** @param array<string, mixed> $answer */
function agreeResult(mixed $test, string $card, array $answer, DeviceSignature $signed): Result
{
    return Proposals::answer($test->company, $test->scene->workerId, $card, $answer, $answer['decision'] === 'approve' ? $signed : null);
}

/** Čím server odpověď z telefonu odmítl, slovy pro řemeslníka. @param array<string, mixed> $answer */
function agreeRefusal(mixed $test, string $card, array $answer): ?string
{
    $hash = Proposals::load($test->company, $card)->payload_hash;

    return agreeResult($test, $card, $answer, new DeviceSignature($hash, $test->key->sign(ProposalSignature::message($test->company->id, $card, $hash, $answer))))->reason;
}

/** Bára při myšlení nad zakázkou píše zákazníkovi vlastními slovy; vrátí, jestli zpráva odešla bez karty. */
function agreeWrites(mixed $test, string $topic = 'messages'): bool
{
    agreeLater($test);
    $job = $test->scene->jobId;
    $before = TradesmanTurns::outbound($test->company);
    CompanyActions::run($test->company, new RecordCue('job', $job, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $test->company->timezone->localDate(now())));
    FakeModel::swap([Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Dobrý den, přijedeme v osm.', 'topic' => $topic], id: 'call_write'), ReplyTurns::checkPasses(), ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($test->company->id, 'job', $job, AssistantMode::Watcher);

    return TradesmanTurns::outbound($test->company) > $before;
}

/** Platné dohody: druh, rozsah a jestli u nich řemeslník ve střetu řekl „jednej sama“. @return list<array{string, ?string, bool}> */
function agreeInForce(mixed $test): array
{
    $rules = array_map(fn (RuleInEffect $rule): array => [$rule->kind, $rule->scopeType, $rule->settles !== []], CompanyContext::run($test->company->id, fn (): array => app(RulesInEffect::class)->everything()));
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
        ->and($shown['asks_because'])->toStartWith('Chceš, abych ve všem jednala sama. Platí pro: ')->toEndWith(sprintf(AGREE_CROSSING, 'běžné zprávy zákazníkům sama nepíšu', 'u běžných zpráv'))
        ->and(AgreementCards::options($shown))->toBe(agreeChoices($ban))
        ->and(agreeInForce($this))->toBe([['never_initiate', 'company', false]]);

    expect(agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $ban, $choice)))->toBeNull()
        ->and(agreeInForce($this))->toBe([['autonomy', 'person', $sent], ['never_initiate', 'company', false]])
        ->and(agreeWrites($this))->toBe($sent);
})->with(['„Jednej sama“' => ['act', true], '„Ptej se dál“' => ['ask', false]]);

it('„Zamítnout“ nezapíše nic', function () {
    agreeEarlier($this, AGREE_BAN, 'company');

    expect(agreeAnswer($this, agreeCard($this, AGREE_ACT, 'person', $this->novak), ['decision' => 'decline']))->toBeNull()
        ->and(agreeInForce($this))->toBe([['never_initiate', 'company', false]]);
});

it('nová dohoda omezuje: „Jednej sama“ nechá dřívější povolení v místě střetu platit, „Ptej se dál“ ne; samo se nemění', function (array $new, string $choice, bool $sent) {
    $act = agreeEarlier($this, AGREE_ACT, 'person', $this->novak);
    $card = agreeCard($this, $new, 'company');
    $shown = agreeShown($this, $card);
    expect($shown['asks_because'])->toContain('. Máme ale domluveno, že ve všem jednám sama. Platí pro: ')->toEndWith('. Mám u běžných zpráv jednat sama, nebo se ptát dál?')
        ->and(AgreementCards::options($shown))->toBe(agreeChoices($act));

    expect(agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $act, $choice)))->toBeNull()
        ->and(agreeInForce($this))->toEqualCanonicalizing([['autonomy', 'person', false], [$new['kind'], 'company', $sent]])
        ->and(Rules::inEffect($this->company, 'autonomy', Rules::customer($this->novak))?->versionId)->toBe($act)
        ->and(agreeWrites($this))->toBe($sent);
})->with([
    'zákaz' => [AGREE_BAN], '„zeptej se“' => [AGREE_ASK],
])->with(['„Jednej sama“' => ['act', true], '„Ptej se dál“' => ['ask', false]]);

it('„Jednej sama“ platí jen u toho povolení: jinému zákazníkovi drží nový zákaz', function () {
    $act = agreeEarlier($this, AGREE_ACT, 'person', $this->novak);
    $other = $this->scene->otherCustomer();
    $card = agreeCard($this, AGREE_BAN, 'company');
    agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $act, 'act'));

    $denied = fn (string $person): bool => Rules::ban($this->company, $person, 'messages') !== null;
    expect([$denied($this->novak), $denied($other->customerId)])->toBe([false, true]);
});

it('zakázka × člověk: zákaz všech zpráv na zakázce proti povolení jedné oblasti u člověka', function () {
    $receipts = ['kind' => 'autonomy', 'params' => ['level' => 'act', 'area' => 'appointments'], 'sentence' => 'Termíny vyřizuj sama.'];
    $act = agreeEarlier($this, $receipts, 'person', $this->novak);
    $card = agreeCard($this, ['kind' => 'never_initiate', 'params' => ['forbids' => true], 'sentence' => 'Sama nezahajuj zprávy.'], 'job', $this->scene->jobId);
    expect(AgreementCards::options(agreeShown($this, $card)))->toBe(agreeChoices($act));

    agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $act, 'act'));

    $about = fn (string $area): bool => Rules::decide($this->company, Rules::initiatedMessage($area, $area, true, $this->novak, jobId: $this->scene->jobId))->allowed();
    // Střet byl o termínech; ostatní zprávy na zakázce drží zákaz.
    expect([$about('appointments'), $about('messages')])->toBe([true, false]);
});

it('skupina × firma: povolení pro nové zákazníky proti zákazu firmy', function () {
    $ban = agreeEarlier($this, AGREE_BAN, 'company');
    $card = agreeCard($this, AGREE_ACT, 'group', 'new');

    expect(AgreementCards::options(agreeShown($this, $card)))->toBe(agreeChoices($ban))
        ->and(agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $ban, 'act')))->toBeNull()
        ->and(agreeInForce($this))->toBe([['autonomy', 'group', true], ['never_initiate', 'company', false]]);
});

it('povolení peněz chce podpis a karta s ním počítá: střet se zákazem zpráv o penězích řekne', function () {
    $ban = agreeEarlier($this, ['kind' => 'never_initiate', 'params' => ['forbids' => true, 'topic' => 'money']], 'company');
    // Nabídky už u něj rozhoduje přesnější dohoda: zbývají peníze samy, kde povolení bez podpisu neplatí.
    agreeEarlier($this, ['kind' => 'autonomy', 'params' => ['level' => 'act', 'area' => 'quote_follow_ups']], 'person', $this->novak);
    $card = agreeCard($this, AGREE_ACT, 'person', $this->novak);

    expect(AgreementCards::options(agreeShown($this, $card)))->toBe(agreeChoices($ban))
        ->and(agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $ban, 'act')))->toBeNull()
        ->and(Rules::ban($this->company, $this->novak, 'money'))->toBeNull();
});

it('bez střetu je karta jako dřív: prosté schválení a zamítnutí', function (Closure $given) {
    $shown = agreeShown($this, $given($this));

    expect($shown)->not->toHaveKey('asks_because')
        ->and(AgreementCards::options($shown))->toBe([['decision' => 'approve'], ['decision' => 'decline']]);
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

const AGREE_VISITS = ['kind' => 'autonomy', 'params' => ['level' => 'act', 'area' => 'appointments'], 'sentence' => 'Ve věcech o termínech jednej sama.'];

const AGREE_REMIND = ['kind' => 'autonomy', 'params' => ['level' => 'act', 'area' => 'quote_follow_ups']];

const AGREE_MONEY_BAN = ['kind' => 'never_initiate', 'params' => ['forbids' => true, 'topic' => 'money'], 'sentence' => 'Sama nezahajuj zprávy o penězích.'];

/** Jak dohody rozhodnou o zprávě, kterou Bára zahájí sama; `$trusted` = téma určil kód (šablona). */
function agreeDecides(mixed $test, string $area, string $topic, bool $trusted, ?string $person = null): Execution
{
    return Rules::decide($test->company, Rules::initiatedMessage($area, $topic, $trusted, $person ?? $test->novak))->execution;
}

/** Karta nové dohody `$new` pro firmu, na které řemeslník ve střetu s `$with` odpoví `$choice`. @param array{kind: string, params: array<string, mixed>, sentence: string} $new */
function agreeSettled(mixed $test, array $new, string $with, string $choice): void
{
    $card = agreeCard($test, $new, 'company');
    expect(agreeAnswer($test, $card, AgreementCards::approval($test->company, $card, $with, $choice)))->toBeNull();
}

it('scénář 46: „na zprávy se ptej“ a „termíny vyřizuj sama“: karta řekne střet a volba platí i pro vlastní text, u kterého téma určil model', function (array $first, array $second, string $choice, bool $sent) {
    $earlier = agreeEarlier($this, $first, 'company');
    $card = agreeCard($this, $second, 'company');
    $shown = agreeShown($this, $card);
    expect($shown['asks_because'] ?? null)->toStartWith('Chceš, abych ')->toContain(' Máme ale domluveno, že ')
        ->and(AgreementCards::options($shown))->toBe(agreeChoices($earlier));

    expect(agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $earlier, $choice)))->toBeNull()
        ->and(agreeWrites($this, 'appointments'))->toBe($sent)
        // Ostatní zprávy drží „zeptej se“ dál; termín, který vyřizuje kód, povolení pouští vždycky.
        ->and(agreeWrites($this))->toBeFalse()
        ->and(Rules::decide($this->company, Rules::ofArea('appointments', $this->novak))->allowed())->toBeTrue();
})->with([
    'nejdřív „ptej se“' => [AGREE_ASK, AGREE_VISITS], 'nejdřív povolení' => [AGREE_VISITS, AGREE_ASK],
])->with(['„Jednej sama“' => ['act', true], '„Ptej se dál“' => ['ask', false]]);

it('scénář 46: odhad tématu od modelu neobejde zákaz, konkrétnější ani pozdější „zeptej se“ a bez „zeptej se“, u kterého volba padla, neplatí', function (Closure $then, string $topic, Execution $expected) {
    $ask = agreeEarlier($this, AGREE_ASK, 'company');
    agreeSettled($this, AGREE_VISITS, $ask, 'act');
    expect(agreeDecides($this, 'messages', 'appointments', false))->toBe(Execution::Allow);

    $then($this, $ask);

    expect(agreeDecides($this, 'messages', $topic, false))->toBe($expected);
})->with([
    'zákaz o penězích: model by mohl peníze vydávat za termín' => [fn ($test) => agreeEarlier($test, AGREE_MONEY_BAN, 'company'), 'appointments', Execution::Deny],
    'zákaz běžných zpráv' => [fn ($test) => agreeEarlier($test, AGREE_BAN, 'company'), 'appointments', Execution::Deny],
    'zákaz u člověka' => [fn ($test) => agreeEarlier($test, ['kind' => 'never_initiate', 'params' => ['forbids' => true]], 'person', $test->novak), 'appointments', Execution::Deny],
    '„na zprávy se ptej“ u člověka' => [fn ($test) => agreeEarlier($test, AGREE_ASK, 'person', $test->novak), 'appointments', Execution::RequireApproval],
    '„u termínů se ptej“ u člověka' => [fn ($test) => agreeEarlier($test, ['kind' => 'autonomy', 'params' => ['level' => 'ask', 'area' => 'appointments']], 'person', $test->novak), 'appointments', Execution::RequireApproval],
    'text, který model označil za peníze' => [fn () => null, 'money', Execution::RequireApproval],
    'text o penězích, když platí i „u peněz se ptej“' => [fn ($test) => agreeEarlier($test, ['kind' => 'autonomy', 'params' => ['level' => 'ask', 'area' => 'money']], 'company'), 'money', Execution::RequireApproval],
    '„zeptej se“ skončilo: volba byla jen o něm' => [fn ($test, $ask) => CompanyActions::run($test->company, new EndRule($ask), actor: Rules::tradesman($test->company)), 'appointments', Execution::RequireApproval],
]);

it('scénář 46: volba nepustí zprávu, u které se neví zakázka a na jedné z nich platí zákaz, ani zprávu zákazníkovi, který si nepřeje, aby mu Bára psala', function () {
    $ask = agreeEarlier($this, AGREE_ASK, 'company');
    agreeSettled($this, AGREE_VISITS, $ask, 'act');
    agreeEarlier($this, ['kind' => 'never_initiate', 'params' => ['forbids' => true]], 'job', $this->scene->jobId);

    expect(Rules::decide($this->company, Rules::initiatedMessage('messages', 'appointments', false, $this->novak, certainty: Certainty::Within))->execution)->toBe(Execution::Deny);

    $quiet = $this->scene->otherCustomer()->customerId;
    expect(agreeDecides($this, 'messages', 'appointments', false, $quiet))->toBe(Execution::Allow);
    Outbound::silent($this->company, $quiet);

    expect(agreeDecides($this, 'messages', 'appointments', false, $quiet))->toBe(Execution::RequireApproval);
});

it('scénář 46: „Jednej sama“ proti zákazu pustí připomenutí termínu z kódu, vlastní text o termínu drží zákaz dál', function () {
    $visits = agreeEarlier($this, AGREE_VISITS, 'person', $this->novak);
    $card = agreeCard($this, ['kind' => 'never_initiate', 'params' => ['forbids' => true], 'sentence' => 'Sama nezahajuj zprávy.'], 'job', $this->scene->jobId);
    agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $visits, 'act'));
    $about = fn (string $area, bool $trusted): Execution => Rules::decide($this->company, Rules::initiatedMessage($area, 'appointments', $trusted, $this->novak, jobId: $this->scene->jobId))->execution;

    expect([$about('appointments', true), $about('messages', false)])->toBe([Execution::Allow, Execution::Deny]);
});

it('„termíny vyřizuj sama“ je užší než „ve všem se ptej“: střet to není a karta mlčí', function () {
    agreeEarlier($this, ['kind' => 'autonomy', 'params' => ['level' => 'ask']], 'company');

    expect(agreeShown($this, agreeCard($this, AGREE_VISITS, 'company')))->not->toHaveKey('asks_because');
});

const AGREE_MONEY_ASK = ['kind' => 'autonomy', 'params' => ['level' => 'ask', 'area' => 'money'], 'sentence' => 'Ve věcech o penězích se nejdřív zeptej.'];

const AGREE_WRITE = ['kind' => 'autonomy', 'params' => ['level' => 'act', 'area' => 'messages'], 'sentence' => 'Zprávy piš sama.'];

it('„nabídky připomínej sama“ a „u peněz se ptej“ u Novákové: volba rozhodne o šabloně i o vlastním textu stejně', function (string $choice, Execution $expected) {
    $remind = agreeEarlier($this, AGREE_REMIND, 'company');
    $card = agreeCard($this, AGREE_MONEY_ASK, 'person', $this->novak);
    expect(agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $remind, $choice)))->toBeNull();

    expect([agreeDecides($this, 'quote_follow_ups', 'quote_follow_ups', true), agreeDecides($this, 'messages', 'quote_follow_ups', false)])->toBe([$expected, $expected])
        ->and(agreeDecides($this, 'messages', 'money', false))->toBe(Execution::RequireApproval);

    agreeEarlier($this, AGREE_MONEY_BAN, 'company');
    expect(agreeDecides($this, 'messages', 'quote_follow_ups', false))->toBe(Execution::Deny);
})->with(['„Jednej sama“' => ['act', Execution::Allow], '„Ptej se dál“' => ['ask', Execution::RequireApproval]]);

it('„zprávy piš sama“ a „u peněz se ptej“: karta dohody střet řekne a volba platí pro vlastní text i pro upomínku faktury', function (array $first, array $second, string $choice, Execution $expected) {
    $earlier = agreeEarlier($this, $first, 'company');
    $card = agreeCard($this, $second, 'company');
    expect(AgreementCards::options(agreeShown($this, $card)))->toBe(agreeChoices($earlier));
    agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $earlier, $choice));

    expect([agreeDecides($this, 'messages', 'money', false), agreeDecides($this, 'messages', 'money', true)])->toBe([$expected, $expected])
        ->and(agreeDecides($this, 'messages', 'messages', false))->toBe(Execution::Allow)
        ->and(agreeDecides($this, 'money', 'money', true))->toBe(Execution::RequireApproval);
})->with([
    'nejdřív zprávy' => [AGREE_WRITE, AGREE_MONEY_ASK], 'nejdřív peníze' => [AGREE_MONEY_ASK, AGREE_WRITE],
])->with(['„Jednej sama“' => ['act', Execution::Allow], '„Ptej se dál“' => ['ask', Execution::RequireApproval]]);

it('známé riziko scénáře 46: zprávu o penězích, kterou model označí za termín, „u peněz se ptej“ nezachytí; zákaz ano', function () {
    agreeEarlier($this, AGREE_MONEY_ASK, 'company');
    $ask = agreeEarlier($this, AGREE_ASK, 'company');
    agreeSettled($this, AGREE_VISITS, $ask, 'act');

    expect(agreeDecides($this, 'messages', 'money', false))->toBe(Execution::RequireApproval)
        ->and(agreeDecides($this, 'messages', 'appointments', false))->toBe(Execution::Allow);

    agreeEarlier($this, AGREE_MONEY_BAN, 'company');
    expect(agreeDecides($this, 'messages', 'appointments', false))->toBe(Execution::Deny);
});

it('povolení peněz pustí vlastní text ve střetu jen podepsané: bez podpisu dohoda nevznikne', function () {
    $ask = agreeEarlier($this, AGREE_ASK, 'company');
    $card = agreeCard($this, ['kind' => 'autonomy', 'params' => ['level' => 'act', 'area' => 'money'], 'sentence' => 'Ve věcech o penězích jednej sama.'], 'company');
    $answer = AgreementCards::approval($this->company, $card, $ask, 'act');

    expect(agreeShown($this, $card)['requires_signature'])->toBeTrue()
        ->and(Proposals::answer($this->company, $this->scene->workerId, $card, $answer)->ok())->toBeFalse()
        ->and(agreeDecides($this, 'messages', 'money', false))->toBe(Execution::RequireApproval)
        ->and(agreeAnswer($this, $card, $answer))->toBeNull()
        ->and(agreeDecides($this, 'messages', 'money', false))->toBe(Execution::Allow);
});

it('#2548: „nabídky připomínej sama“ a potom „o penězích nepiš“: karta řekne střet a volba rozhodne o připomínkách', function (string $choice, Execution $reminder) {
    $remind = agreeEarlier($this, AGREE_REMIND, 'company');
    $card = agreeCard($this, AGREE_MONEY_BAN, 'company');
    $shown = agreeShown($this, $card);
    expect($shown['asks_because'] ?? null)->toStartWith('Chceš, abych ')->toContain(' Máme ale domluveno, že ')
        ->and(AgreementCards::options($shown))->toBe(agreeChoices($remind));

    expect(agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $remind, $choice)))->toBeNull()
        ->and(agreeDecides($this, 'quote_follow_ups', 'quote_follow_ups', true))->toBe($reminder)
        ->and(agreeDecides($this, 'money', 'money', true))->toBe(Execution::Deny)
        // Vlastní text o nabídce: téma určil model, zákaz ho drží.
        ->and(agreeDecides($this, 'messages', 'quote_follow_ups', false))->toBe(Execution::Deny);
})->with(['„Jednej sama“' => ['act', Execution::Allow], '„Ptej se dál“' => ['ask', Execution::RequireApproval]]);

it('#2548: „Zamítnout“ nechá připomínky běžet a zákaz nevznikne', function () {
    agreeEarlier($this, AGREE_REMIND, 'company');
    agreeAnswer($this, agreeCard($this, AGREE_MONEY_BAN, 'company'), ['decision' => 'decline']);

    expect(agreeInForce($this))->toBe([['autonomy', 'company', false]])
        ->and(agreeDecides($this, 'quote_follow_ups', 'quote_follow_ups', true))->toBe(Execution::Allow);
});

it('#2548 v opačném pořadí: po „o penězích nepiš“ je „nabídky připomínej sama“ užší poslední slovo, karta mlčí a připomínky jdou', function () {
    agreeEarlier($this, AGREE_MONEY_BAN, 'company');
    $card = agreeCard($this, [...AGREE_REMIND, 'sentence' => 'Připomínej sama.'], 'company');

    expect(agreeShown($this, $card))->not->toHaveKey('asks_because')
        ->and(agreeAnswer($this, $card, AgreementCards::approval($this->company, $card)))->toBeNull()
        ->and(agreeDecides($this, 'quote_follow_ups', 'quote_follow_ups', true))->toBe(Execution::Allow);
});

it('#2548: výchozí „nabídky připomínej sama“, které řemeslník neřekl, pozdější zákaz přebije beze slova', function () {
    agreeEarlier($this, AGREE_REMIND, 'company', origin: 'default');
    $card = agreeCard($this, AGREE_MONEY_BAN, 'company');

    expect(agreeShown($this, $card))->not->toHaveKey('asks_because')
        ->and(agreeAnswer($this, $card, AgreementCards::approval($this->company, $card)))->toBeNull()
        ->and(agreeDecides($this, 'quote_follow_ups', 'quote_follow_ups', true))->toBe(Execution::Deny);
});

it('„Jednej sama“ platí jen ve střetu, který karta řekla: širší zákaz, u kterého se má ptát, i zákaz řečený později drží dál', function (array $order) {
    $remind = agreeEarlier($this, AGREE_REMIND, 'company');
    $wide = ['kind' => 'never_initiate', 'params' => ['forbids' => true], 'sentence' => 'Sama nezahajuj zprávy.'];
    foreach ($order as [$which, $choice]) {
        agreeSettled($this, $which === 'wide' ? $wide : AGREE_MONEY_BAN, $remind, $choice);
    }

    expect(agreeDecides($this, 'quote_follow_ups', 'quote_follow_ups', true))->toBe(Execution::RequireApproval);
})->with([
    'širší zákaz dřív' => [[['wide', 'ask'], ['money', 'act']]],
    'širší zákaz později' => [[['money', 'act'], ['wide', 'ask']]],
]);

it('kříží-li se nová dohoda se dvěma, karta má dvě otázky a každá odpověď platí jen ve svém střetu', function (string $acts) {
    $bans = ['messages' => agreeEarlier($this, AGREE_BAN, 'company'), 'money' => agreeEarlier($this, AGREE_MONEY_BAN, 'company')];
    $card = agreeCard($this, AGREE_ACT, 'person', $this->novak);
    $shown = agreeShown($this, $card);
    expect(AgreementCards::options($shown))->toBe([['decision' => 'decline']])
        ->and(array_column($shown['agreements']['crossings'], 'between'))->toEqualCanonicalizing([['0', $bans['messages']], ['0', $bans['money']]])
        ->and(implode(' ', array_column($shown['agreements']['crossings'], 'question')))->toContain(sprintf(AGREE_CROSSING, 'běžné zprávy zákazníkům sama nepíšu', 'u běžných zpráv'), sprintf(AGREE_CROSSING, 'zákazníkům o penězích sama nepíšu', 'u zpráv o penězích'));

    $answer = AgreementCards::approval($this->company, $card, $bans[$acts], 'act');
    expect(agreeAnswer($this, $card, [...$answer, 'crossings' => [$answer['crossings'][0]]]))->toBe('rule_crossing_changed')
        ->and(agreeAnswer($this, $card, $answer))->toBeNull();

    $decided = ['messages' => agreeDecides($this, 'messages', 'messages', true), 'money' => agreeDecides($this, 'money', 'money', true)];
    $other = $acts === 'messages' ? 'money' : 'messages';
    expect([$decided[$acts], $decided[$other]])->toBe([Execution::Allow, Execution::RequireApproval]);
})->with(['messages', 'money']);

/** Novákové „ve všem jednej sama“, z karty podepsané zařízením, nebo nepodepsané; při střetu odpověď „Ptej se dál“. */
function agreeEverything(mixed $test, bool $signed): string
{
    if (! $signed) {
        return agreeEarlier($test, AGREE_ACT, 'person', $test->novak);
    }
    $card = agreeCard($test, AGREE_ACT, 'person', $test->novak);
    expect(agreeAnswer($test, $card, agreeShown($test, $card)['answer_options'][0]))->toBeNull();

    return (string) Rules::inEffect($test->company, 'autonomy', Rules::customer($test->novak))?->versionId;
}

/** Zpráva o penězích Novákové, téma z kódu; `$signed` = úkon chce podepsané povolení. */
function agreeMoney(mixed $test, bool $signed): Execution
{
    return Rules::decide($test->company, Rules::initiatedMessage('money', 'money', true, $test->novak, needsSignedAgreement: $signed))->execution;
}

it('„Jednej sama“ u zákazu běžných zpráv nepustí peníze, o kterých je u Novákové domluveno jinak', function (array $money, Execution $expected, bool $signed) {
    $act = agreeEverything($this, $signed);
    agreeEarlier($this, $money, 'person', $this->novak);
    expect(agreeMoney($this, $signed))->toBe($expected);

    agreeSettled($this, AGREE_BAN, $act, 'act');

    expect(agreeDecides($this, 'messages', 'messages', true))->toBe(Execution::Allow)
        ->and(agreeMoney($this, $signed))->toBe($expected);
})->with([
    'zákaz' => [AGREE_MONEY_BAN, Execution::Deny],
    '„zeptej se“' => [['kind' => 'autonomy', 'params' => ['level' => 'ask', 'area' => 'money']], Execution::RequireApproval],
])->with(['nepodepsané povolení' => [false], 'podepsané povolení' => [true]]);

it('dřívější „Ptej se dál“ u peněz platí i po „Jednej sama“ u jiného zákazu', function (bool $signed) {
    agreeEarlier($this, AGREE_MONEY_BAN, 'company');
    $act = agreeEverything($this, $signed);

    agreeSettled($this, AGREE_BAN, $act, 'act');

    expect(agreeDecides($this, 'messages', 'messages', true))->toBe(Execution::Allow)
        ->and(agreeMoney($this, $signed))->toBe(Execution::RequireApproval);
})->with(['nepodepsané povolení' => [false], 'podepsané povolení' => [true]]);

it('stejný zákaz na dvou zakázkách: „Jednej sama“ u jedné druhou neuvolní', function () {
    $visits = agreeEarlier($this, AGREE_VISITS, 'person', $this->novak);
    $stairs = Jobs::create($this->company, $this->novak, 'Schody');
    $ban = ['kind' => 'never_initiate', 'params' => ['forbids' => true], 'sentence' => 'Sama nezahajuj zprávy.'];
    foreach ([[$stairs, 'ask'], [$this->scene->jobId, 'act']] as [$job, $choice]) {
        $card = agreeCard($this, $ban, 'job', $job);
        agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $visits, $choice));
    }
    $about = fn (string $job): Execution => Rules::decide($this->company, Rules::initiatedMessage('appointments', 'appointments', true, $this->novak, jobId: $job))->execution;

    expect([$about($stairs), $about($this->scene->jobId)])->toBe([Execution::RequireApproval, Execution::Allow]);
});

it('zákaz, který přibyl až po zobrazení karty, její „Jednej sama“ neuvolní', function () {
    $ban = agreeEarlier($this, AGREE_BAN, 'company');
    $card = agreeCard($this, AGREE_ACT, 'person', $this->novak);
    expect(AgreementCards::options(agreeShown($this, $card)))->toBe(agreeChoices($ban));
    agreeEarlier($this, AGREE_MONEY_BAN, 'company');

    agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $ban, 'act'));

    expect(agreeMoney($this, false))->not->toBe(Execution::Allow)->and(agreeMoney($this, true))->not->toBe(Execution::Allow);
});

it('parťák muž se na kartě ptá a starou odmítne ve svém rodě', function () {
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->company->id)->update(['assistant_gender' => 'male']);
    $card = agreeCard($this, AGREE_ACT, 'person', $this->novak);
    $ban = agreeEarlier($this, AGREE_BAN, 'company');

    expect(agreeShown($this, $card)['asks_because'])->toEndWith('běžné zprávy zákazníkům sám nepíšu. Mám u běžných zpráv jednat sám, nebo se ptát dál?')
        ->and(agreeRefusal($this, $card, ['decision' => 'approve']))->toBe('Naše dohody se mezitím změnily, tak jsem tuhle neuložil. Podívej se na ni prosím znovu.')
        ->and($ban)->toBeString();
});

it('nová slova volbu nahrazené dohody nepřevezmou: karta střet řekne znovu', function () {
    $ban = agreeEarlier($this, AGREE_BAN, 'company');
    $card = agreeCard($this, AGREE_ACT, 'person', $this->novak);
    agreeAnswer($this, $card, AgreementCards::approval($this->company, $card, $ban, 'act'));
    $old = (string) Rules::inEffect($this->company, 'autonomy', Rules::customer($this->novak))?->versionId;

    expect(AgreementCards::options(agreeShown($this, agreeCard($this, AGREE_ACT, 'person', $this->novak, supersedes: $old))))->toBe(agreeChoices($ban));
});

it('stará karta: odpověď na jiný střet, než jaký teď je, se odmítne a nic se nezapíše', function (Closure $meanwhile) {
    $card = agreeCard($this, AGREE_ACT, 'person', $this->novak);
    $answer = $meanwhile($this, $card);
    $before = agreeInForce($this);

    expect(agreeAnswer($this, $card, $answer))->toBe('rule_crossing_changed')
        ->and(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Pending)
        ->and(agreeRefusal($this, $card, $answer))->toBe('Naše dohody se mezitím změnily, tak jsem tuhle neuložila. Podívej se na ni prosím znovu.')
        ->and(agreeInForce($this))->toBe($before);
})->with([
    'střet přibyl, karta nabízela jen „Schválit“' => [function ($test, $card): array {
        $answer = agreeShown($test, $card)['answer_options'][0];
        agreeEarlier($test, AGREE_BAN, 'company');

        return $answer;
    }],
    'střet přibyl a souhlas říká větou' => [function ($test): array {
        agreeEarlier($test, AGREE_BAN, 'company');

        return ['decision' => 'approve'];
    }],
    'zákaz mezitím skončil' => [function ($test, $card): array {
        $ban = agreeEarlier($test, AGREE_BAN, 'company');
        $answer = AgreementCards::approval($test->company, $card, $ban, 'act');
        CompanyActions::run($test->company, new EndRule($ban), actor: Rules::tradesman($test->company));

        return $answer;
    }],
    'zákaz se mezitím nahradil „zeptej se“' => [function ($test, $card): array {
        $ban = agreeEarlier($test, AGREE_BAN, 'company');
        $answer = AgreementCards::approval($test->company, $card, $ban, 'act');
        CompanyActions::run($test->company, new EndRule($ban), actor: Rules::tradesman($test->company));
        agreeLater($test);
        agreeEarlier($test, AGREE_ASK, 'company');

        return $answer;
    }],
]);

it('volbu karta přijme jen celou, jen se souhlasem a jen u dohody', function (array $answer, bool $otherCommand) {
    $ban = agreeEarlier($this, AGREE_BAN, 'company');
    $card = $otherCommand ? Proposals::approval($this->company, $this->room) : agreeCard($this, AGREE_ACT, 'person', $this->novak);

    expect(agreeAnswer($this, $card, json_decode(str_replace('{with}', $ban, json_encode($answer)), true)))->toBe('invalid_answer');
})->with([
    'bez dohody' => [['decision' => 'approve', 'crossings' => [['decision' => 'act']]], false],
    'jediná dohoda' => [['decision' => 'approve', 'crossings' => [['between' => ['0'], 'decision' => 'act']]], false],
    'na jeden střet dvakrát' => [['decision' => 'approve', 'crossings' => [['between' => ['0', '{with}'], 'decision' => 'act'], ['between' => ['0', '{with}'], 'decision' => 'ask']]], false],
    'jiná volba' => [['decision' => 'approve', 'crossings' => [['between' => ['0', '{with}'], 'decision' => 'both']]], false],
    'se zamítnutím' => [['decision' => 'decline', 'crossings' => [['between' => ['0', '{with}'], 'decision' => 'act']]], false],
    'jiný příkaz' => [['decision' => 'approve', 'crossings' => [['between' => ['0', '{with}'], 'decision' => 'act']]], true],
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
