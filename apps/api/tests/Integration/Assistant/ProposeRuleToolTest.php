<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\BankAccounts\AccountNumberMentions;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Převod věty na dohodu (#261) přes šev tahu s fake modelem (šev 3): Bára větu řemeslníka zařadí
 * do katalogu a navrhne `propose_rule`, kód ověří druh a rozsah a složí kartu; dohoda vznikne až
 * po souhlasu řemeslníka. Řádky 2–4 tabulky testů #261; řádek 1 (uloženo, ve složce) testují
 * `FreeRuleTest` a `DossierContentsTest`. Dál nahrazení dohody na stejné úrovni a ceny a slevy, které
 * dohodou ani pamětí nejsou nikdy (review #1265). Že model větu zařadí dobře, měří eval.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

/** Člověk z přípravy testu, jehož ID slepý fake smí poslat (důvod v `knows`). */
function rulePerson(string $id): string
{
    BlindFake::knows($id, 'člověk z přípravy testu; Bára ho v rozhovoru najde přes search_records (test „s adresou z výsledku search_records“), tady ten krok test vynechává');

    return $id;
}

/** Test chyby: ID rozsahu nebo dohody, které nástroj má odmítnout; test ho posílá schválně. */
function ruleRefused(string $id): string
{
    BlindFake::knows($id, 'test chyby: id z přípravy testu nebo jiné firmy, které nástroj má odmítnout; posílá ho schválně');

    return $id;
}

const OFFERS = 'Nabídky urguj po pěti dnech.';

/** Řemeslník řekne `$said` a Bára zavolá `propose_rule` s `$input` (bez cen a slev, pokud vstup neřekne jinak). */
function ruleCall(Appointments $scene, string $said, array $input): FakeModel
{
    $input = ['about_price_or_discount' => false, ...$input];
    $model = TradesmanTurns::ask($scene, $said, [Reply::withToolCall(ProposeRuleTool::NAME, $input, id: 'call_rule'), Reply::withText('Potvrď to na kartě a budu se tím řídit.')]);
    Turns::drainEvents();

    return $model;
}

/**
 * Výsledek volání pro model bez poznámky tahu o zbývajících voláních: text a jestli je to chyba.
 *
 * @return array{0: string, 1: bool}
 */
function ruleResult(FakeModel $model): array
{
    [$text, $error] = ReplyTurns::results($model)[0];

    return [explode("\n\nV tomto tahu", $text)[0], $error];
}

/** @return list<array{id: string, subject: string, status: string, payload: array<string, mixed>}> karty dohod firmy */
function ruleCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [AgreeRuleCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'subject' => "{$card->subject_type}:{$card->subject_id}", 'status' => $card->status, 'payload' => json_decode($card->payload, true)])->all());
}

function ruleAnswer(Appointments $scene, string $decision): string
{
    $card = ruleCards($scene)[0]['id'];
    Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => $decision]);
    Turns::drainEvents();

    return $card;
}

/**
 * Volání `propose_rule` přímo, mimo bránu a schéma vstupu, v posledním tahu rozhovoru: co hlídá
 * nástroj sám (review #1265 L4).
 */
function ruleDefer(Appointments $scene, array $input, bool $withPriceFlag = true): Deferral|ToolOutcome
{
    $input = $withPriceFlag ? ['about_price_or_discount' => false, ...$input] : $input;
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($scene->company->id, $scene->workerId));

    return app(ProposeRuleTool::class)->defer(new ToolCall('call_direct', ProposeRuleTool::NAME, json_encode($input, JSON_THROW_ON_ERROR)), $run);
}

/** @return list<array<string, mixed>> uložené verze dohod firmy */
function storedRules(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('rule_versions')->orderBy('created_at')->get()->map(fn (object $row) => (array) $row)->all());
}

// Řádek 2: věta mimo vynucené druhy je volná dohoda s kanonickou větou; Bára neřekne „neumím hlídat“.
it('„Nabídky urguj po pěti dnech“: karta s větou a rozsahem, bez souhlasu žádná dohoda; po „ano“ volná dohoda od řemeslníka', function () {
    $model = ruleCall($this->scene, 'Nabídky mi urguj až po pěti dnech.', ['kind' => 'free', 'sentence' => '  '.OFFERS.' ', 'scope' => 'company']);
    [$card] = ruleCards($this->scene);

    expect(ruleResult($model))->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['subject'])->toBe("conversation:{$this->scene->workerId}")
        ->and($card['status'])->toBe('pending')
        ->and($card['payload']['text'])->toBe('Mám se tím řídit? „'.OFFERS.'“ Platí pro: celá firma.')
        // jsonb klíče přerovná, záleží jen na obsahu.
        ->and($card['payload']['command'])->toEqual(['type' => AgreeRuleCommand::NAME, 'input' => ['kind' => 'free', 'scope_type' => 'company', 'sentence' => OFFERS]])
        ->and(storedRules($this->scene))->toBe([]);

    $cardId = ruleAnswer($this->scene, 'approve');
    [$rule] = storedRules($this->scene);

    expect($rule)->toMatchArray([
        'kind' => 'free',
        'scope_type' => 'company',
        'scope_id' => $this->scene->company->id,
        'canonical_sentence' => OFFERS,
        'origin' => 'sentence',
        'origin_ref' => $cardId,
        'confirmed_by' => $this->scene->workerId,
    ])
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', AgreeRule::class)->sole()))
        ->actor_kind->toBe('tradesman')
        ->outcome->toBe('ok');
});

it('nic z toho, co Bára k dohodě dostane, neříká, že to neumí hlídat', function () {
    $definition = app(TurnTools::class)->get(ProposeRuleTool::NAME)->definition();
    $model = ruleCall($this->scene, 'Nabídky mi urguj až po pěti dnech.', ['kind' => 'free', 'sentence' => OFFERS, 'scope' => 'company']);

    foreach ([$definition->description, $definition->parametersSchema, ruleResult($model)[0], RememberTool::AGREEMENT] as $text) {
        expect($text)->not->toContain('neumíš hlídat')->not->toContain('zatím zapsat neumíš');
    }
});

// Řádek 3.
it('věta bez rozsahu („nikdy neupomínej“): návrh nevznikne a Bára se doptá, pro koho to platí', function () {
    $model = ruleCall($this->scene, 'Nikdy neupomínej.', ['kind' => 'free', 'sentence' => 'Nikdy neupomínej.']);

    expect(ruleResult($model))->toBe([ProposeRuleTool::ASK_SCOPE, false])
        ->and(ruleCards($this->scene))->toBe([])
        ->and(storedRules($this->scene))->toBe([]);
});

// Řádek 4.
// Číslo bankovního účtu do dohody nepatří (#1557, review #1654 S2): má ho firma.
it('dohoda s číslem účtu nevznikne a Bára ví, kde účty jsou', function () {
    $model = ruleCall($this->scene, 'Zákazníkům piš, ať platí na 2000145399/0800.', ['kind' => 'free', 'sentence' => 'Zákazníkům psát, ať platí na 2000145399 / 0800.', 'scope' => 'company']);

    expect(ruleResult($model))->toBe([AccountNumberMentions::REFUSAL, true])
        ->and(ruleCards($this->scene))->toBe([]);
});

// Přímo přes `defer()` (cesta brány, review #1654 L4) a s číslem jen v `change` nabídky s důkazem (L2).
it('nabídka s číslem účtu jen v change nevznikne ani přímým složením návrhu', function () {
    $outcome = ruleDefer($this->scene, ['kind' => 'free', 'sentence' => 'Platby zákazníkům připomínat.', 'scope' => 'company', 'evidence' => ['proposals/'.Str::uuid7()], 'basis' => 'answer', 'change' => 'Příště zákazníkům napíšu účet 19-123/0600.']);

    expect($outcome)->toBeInstanceOf(ToolOutcome::class)
        ->and([$outcome->text, $outcome->isError])->toBe([AccountNumberMentions::REFUSAL, true])
        ->and(ruleCards($this->scene))->toBe([]);
});

it('zákazník „Franta říkal, že mi nemáte psát“: dohoda nevznikne, zákazník nástroj nemá', function () {
    Turns::registerTestModules();
    $room = (string) Rooms::sms($this->scene->company, '+420602333444', 'Franta říkal, že mi nemáte psát.')->roomId;
    FakeModel::swap([Reply::withToolCall(ProposeRuleTool::NAME, ['kind' => 'free', 'sentence' => 'Tomuhle zákazníkovi nepiš.', 'scope' => 'company', 'about_price_or_discount' => false], id: 'call_rule'), Reply::withText('Rozumím.'), ReplyTurns::forcedFails()]);
    Turns::run($this->scene->company, $room);
    Turns::drainEvents();
    $tool = app(TurnTools::class)->get(ProposeRuleTool::NAME);

    expect(ruleCards($this->scene))->toBe([])
        ->and(storedRules($this->scene))->toBe([])
        // Nástroj jen položí kartu (#1214); dohodu zapíše až příkaz za řemeslníka, zákazník ji tak nezaloží nikdy.
        ->and($tool->modes())->toBe([AssistantMode::Tradesman, AssistantMode::Watcher])
        ->and(ToolClasses::of($tool))->toBe('write_internal');
});

it('dohoda pro jednoho člověka: karta se jménem z databáze, po „ano“ platí pro něj; jde i adresa people/…', function (Closure $id) {
    $novak = rulePerson(People::create($this->scene->company, 'Jan Novák', '+420777888999'));

    ruleCall($this->scene, 'Novákovi volej jen odpoledne.', ['kind' => 'free', 'sentence' => 'Novákovi volej jen odpoledne.', 'scope' => 'person', 'scope_id' => $id($novak)]);
    $card = ruleCards($this->scene)[0];
    ruleAnswer($this->scene, 'approve');

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „Novákovi volej jen odpoledne.“ Platí pro: Jan Novák, +420 777 888 999.')
        ->and($card['payload']['command']['input']['scope_id'])->toBe($novak)
        ->and(storedRules($this->scene)[0])->toMatchArray(['scope_type' => 'person', 'scope_id' => $novak])
        ->and(Rules::allInEffect($this->scene->company, 'free', Rules::customer($novak)))->toBe([['person', 'Novákovi volej jen odpoledne.', 'agreement']]);
})->with([
    'ID' => [fn (string $id) => $id],
    'adresa' => [fn (string $id) => "people/{$id}"],
]);

it('tón je druh tone: „Novákovi vykej“ se po „ano“ uloží jako tón pro člověka', function () {
    $novak = rulePerson(People::create($this->scene->company, 'Jan Novák', '+420777888999'));

    ruleCall($this->scene, 'Novákovi vykej.', ['kind' => 'tone', 'sentence' => 'Novákovi vykám.', 'scope' => 'person', 'scope_id' => $novak]);
    ruleAnswer($this->scene, 'approve');

    expect(Rules::inEffect($this->scene->company, 'tone', Rules::customer($novak)))->sentence->toBe('Novákovi vykám.')->scopeType->toBe('person');
});

it('neplatný návrh kartu nezaloží a Bára dostane proč', function (Closure $input, string $reason) {
    $model = ruleCall($this->scene, 'Zapiš si to.', $input($this->scene));

    expect(ruleResult($model))->toBe(["Nic se nenavrhlo: {$reason}", true])
        ->and(ruleCards($this->scene))->toBe([]);
})->with([
    'rozsah, na kterém druh platit nemůže' => [fn (Appointments $s) => ['kind' => 'tone', 'sentence' => 'Tady tykám.', 'scope' => 'job', 'scope_id' => tap($s->jobId, fn (string $job) => BlindFake::knows($job, 'zakázka scény z přípravy testu; Bára ji v rozhovoru najde přes search_records, test ten krok vynechává; odmítnutý je rozsah, ne id'))], 'Tenhle druh dohody na takovém rozsahu platit nemůže.'],
    'firma s ID cizí firmy' => [fn () => ['kind' => 'free', 'sentence' => OFFERS, 'scope' => 'company', 'scope_id' => ruleRefused(Companies::create('Svoboda stavby')->id)], 'Dohoda pro firmu platí jen pro tvoji firmu.'],
    'adresa zakázky u člověka' => [fn (Appointments $s) => ['kind' => 'free', 'sentence' => OFFERS, 'scope' => 'person', 'scope_id' => 'jobs/'.ruleRefused($s->jobId)], 'u person pošli ID nebo adresu people/… z výsledku jiného nástroje.'],
]);

// Živé ověření na Haiku (#261): „Se zákazníkem Dvořákem vždycky vykej“ vedlo ke jménu a telefonu v scope_id.
it('člověk nebo zakázka rozsahu ve firmě není: Bára se dozví, kterým nástrojem ID najde', function (Closure $input, string $recordKind) {
    $model = ruleCall($this->scene, 'Se zákazníkem Dvořákem vždycky vykej.', $input());

    expect(ruleResult($model))->toBe([sprintf(ProposeRuleTool::FIND_SCOPE, SearchRecordsTool::NAME, $recordKind), true])
        ->and(ruleResult($model)[0])->toContain('search_records')->toContain("kinds {$recordKind}")
        ->and(ruleCards($this->scene))->toBe([]);
})->with([
    'jméno a telefon místo ID' => [fn () => ['kind' => 'tone', 'sentence' => 'Panu Dvořákovi vykám.', 'scope' => 'person', 'scope_id' => 'Pavel Dvořák, +420 603 444 555'], 'people'],
    'člověk bez ID' => [fn () => ['kind' => 'free', 'sentence' => OFFERS, 'scope' => 'person'], 'people'],
    'člověk jiné firmy' => [fn () => ['kind' => 'free', 'sentence' => OFFERS, 'scope' => 'person', 'scope_id' => ruleRefused(People::create(Companies::create('Svoboda stavby'), 'Petr Svoboda', '+420602111222'))], 'people'],
    'zakázka jiné firmy' => [fn () => ['kind' => 'free', 'sentence' => OFFERS, 'scope' => 'job', 'scope_id' => ruleRefused(ruleForeignJob())], 'jobs'],
]);

// Odvozený fake: adresu Dvořáka vezme Bára z výsledku `search_records`, který v tahu dostala.
it('s adresou z výsledku search_records pak karta pro Dvořáka vznikne', function () {
    $dvorak = People::create($this->scene->company, 'Pavel Dvořák', '+420603444555');
    $model = TradesmanTurns::ask($this->scene, 'Se zákazníkem Dvořákem vždycky vykej.', [
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Dvořák', 'kinds' => ['people']], id: 'call_search'),
        function (Prompt $prompt): Reply {
            preg_match('~people/[0-9a-f-]{36}~', ReplyTurns::lastResult($prompt), $found);

            return Reply::withToolCall(ProposeRuleTool::NAME, ['kind' => 'tone', 'sentence' => 'Panu Dvořákovi vykám.', 'scope' => 'person', 'scope_id' => $found[0] ?? '', 'about_price_or_discount' => false], id: 'call_rule');
        },
        Reply::withText('Potvrď to na kartě a budu se tím řídit.'),
    ]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[0][0])->toContain("people/{$dvorak}")
        ->and(ruleCards($this->scene)[0]['payload']['text'])->toBe('Mám se tím řídit? „Panu Dvořákovi vykám.“ Platí pro: Pavel Dvořák, +420 603 444 555.');
});

/** Zakázka jiné firmy. */
function ruleForeignJob(): string
{
    $other = Companies::create('Svoboda stavby');

    return Jobs::create($other, People::create($other, 'Petr Svoboda', '+420602111222'));
}

it('dohoda pro všechny zákazníky (role): karta „všichni zákazníci“, po „ano“ platí pro zákazníka', function () {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');

    ruleCall($this->scene, 'Zákazníkům volej jen odpoledne.', ['kind' => 'free', 'sentence' => 'Zákazníkům volej jen odpoledne.', 'scope' => 'role', 'scope_id' => 'customer']);
    $card = ruleCards($this->scene)[0];
    ruleAnswer($this->scene, 'approve');

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „Zákazníkům volej jen odpoledne.“ Platí pro: všichni zákazníci.')
        ->and(Rules::allInEffect($this->scene->company, 'free', Rules::customer($novak)))->toBe([['role', 'Zákazníkům volej jen odpoledne.', 'agreement']]);
});

// Review #1265 L4: nástroj sám, i bez schématu vstupu, nenavrhne vynucený druh, který z věty nejde (okno zpráv má svou akci, #260 b3).
it('přímé volání bez schématu: vynucený druh bez parametrů z věty kartu nezaloží', function (array $input, string $reason) {
    $outcome = ruleDefer($this->scene, $input);

    expect($outcome)->toBeInstanceOf(ToolOutcome::class)
        ->and([$outcome->text, $outcome->isError])->toBe(["Nic se nenavrhlo: {$reason}", true])
        ->and(ruleCards($this->scene))->toBe([]);
})->with([
    'okno zpráv' => [['kind' => 'initiation_window', 'sentence' => 'Piš jen ve všední dny.', 'scope' => 'company'], 'takový druh dohody neznáš, vyber z kind.'],
]);

// Zakladatel 5. 11. 2026: „Sleva se nepovoluje nikdy, ani větou“ (review #1265 S3).
it('dohoda o ceně nebo slevě se nenavrhne: Bára dostane pravdivý důvod', function () {
    $model = ruleCall($this->scene, 'Svobodovi dávej slevu 10 %.', ['kind' => 'free', 'sentence' => 'Svobodovi dávej slevu 10 %.', 'scope' => 'company', 'about_price_or_discount' => true]);

    expect(ruleResult($model))->toBe([ProposeRuleTool::NO_PRICE_RULES, true])
        ->and(ruleCards($this->scene))->toBe([]);
});

it('bez výslovného about_price_or_discount false se nic nenavrhne ani přímo mimo schéma', function () {
    $outcome = ruleDefer($this->scene, ['kind' => 'free', 'sentence' => OFFERS, 'scope' => 'company'], withPriceFlag: false);

    expect($outcome)->toBeInstanceOf(ToolOutcome::class)
        ->and([$outcome->text, $outcome->isError])->toBe([ProposeRuleTool::NO_PRICE_RULES, true])
        ->and(ruleCards($this->scene))->toBe([]);
});

// Vynucené druhy z věty od #260 b3 (`ProposeEnforcedRuleTest`); okno zpráv má svou akci.
it('katalog nabízí nevynucené druhy a vynucené s parametry z věty, s popisem z modulu druhu', function () {
    $schema = json_decode(app(TurnTools::class)->get(ProposeRuleTool::NAME)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect($schema['properties']['kind']['enum'])->toBe(['never_initiate', 'briefing_time', 'tone', 'free'])
        ->and($schema['properties']['kind']['description'])->toContain('free: '.app(RuleKinds::class)->get('free')->guide())
        ->and($schema['required'])->toBe(['kind', 'sentence', 'about_price_or_discount'])
        // Skupinu kód počítá od #260 b2 (`PersonGroups`), proto ji Bára nabízí.
        ->and($schema['properties']['scope']['enum'])->toBe(['company', 'role', 'group', 'person', 'job'])
        ->and($schema['properties']['scope']['description'])->toContain('person: '.app(ScopeTypes::class)->get('person')->guide());
});

it('zamítnutá karta dohodu nezapíše', function () {
    ruleCall($this->scene, 'Nabídky mi urguj až po pěti dnech.', ['kind' => 'free', 'sentence' => OFFERS, 'scope' => 'company']);

    ruleAnswer($this->scene, 'decline');

    expect(storedRules($this->scene))->toBe([])
        ->and(ruleCards($this->scene)[0]['status'])->not->toBe('pending');
});

it('remember s dopadem na zákazníka nic neuloží a pošle Báru k propose_rule', function () {
    $model = TradesmanTurns::ask($this->scene, 'Malování nedělám, to zákazníkům řekni.', [
        Reply::withToolCall(RememberTool::NAME, ['subject' => 'none', 'kind' => 'fact', 'text' => 'Malování nedělám.', 'affects_customer_or_money' => true, 'about_money' => false], id: 'call_remember'),
        Reply::withText('Navrhnu ti to jako dohodu.'),
    ]);

    expect(ruleResult($model))->toBe([RememberTool::AGREEMENT, false])
        ->and(RememberTool::AGREEMENT)->toContain(ProposeRuleTool::NAME)
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('memories')->count()))->toBe(0);
});

// Review #1265 kolo 2 S1 (a): ceny a slevy hlídá jen propose_rule; pokyn o penězích, který cenou není, projde jako dohoda.
it('„Faktury připomínej 3 dny po splatnosti“: remember pošle k propose_rule i s about_money, dohoda vznikne', function () {
    $model = TradesmanTurns::ask($this->scene, 'Faktury připomínej 3 dny po splatnosti.', [
        Reply::withToolCall(RememberTool::NAME, ['subject' => 'none', 'kind' => 'preference', 'text' => 'Faktury připomínat 3 dny po splatnosti.', 'affects_customer_or_money' => true, 'about_money' => true], id: 'call_remember'),
        Reply::withText('Navrhnu ti to jako dohodu.'),
    ]);
    ruleCall($this->scene, 'Ano, navrhni.', ['kind' => 'free', 'sentence' => 'Faktury připomínej 3 dny po splatnosti.', 'scope' => 'company']);

    expect(ruleResult($model))->toBe([RememberTool::AGREEMENT, false])
        ->and(ruleCards($this->scene)[0]['payload']['text'])->toBe('Mám se tím řídit? „Faktury připomínej 3 dny po splatnosti.“ Platí pro: celá firma.')
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('memories')->count()))->toBe(0);
});

it('„Svobodovi slevu 10 %“: remember pošle k propose_rule, a ten ji odmítne pravdivým důvodem', function () {
    $model = TradesmanTurns::ask($this->scene, 'Svobodovi dávej slevu 10 %.', [
        Reply::withToolCall(RememberTool::NAME, ['subject' => 'none', 'kind' => 'preference', 'text' => 'Svobodovi dávat slevu 10 %.', 'affects_customer_or_money' => true, 'about_money' => true], id: 'call_remember'),
        Reply::withText('Navrhnu ti to.'),
    ]);
    $proposed = ruleCall($this->scene, 'Ano.', ['kind' => 'free', 'sentence' => 'Svobodovi dávej slevu 10 %.', 'scope' => 'company', 'about_price_or_discount' => true]);

    expect(ruleResult($model))->toBe([RememberTool::AGREEMENT, false])
        ->and(ruleResult($proposed))->toBe([ProposeRuleTool::NO_PRICE_RULES, true])
        ->and(ruleCards($this->scene))->toBe([])
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('memories')->count()))->toBe(0);
});

// Review #1265 S2: odporující dohoda na stejné úrovni nabídne nahrazení (bod #261).
it('na rozsahu už platí dohoda téhož druhu: Bára ji nejdřív dostane s ID a začátkem platnosti, karta nevznikne', function () {
    $old = Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, OFFERS));
    Rules::id(Rules::agree($this->scene->company, 'tone', 'company', null, 'Zákazníkům tykám.'));

    $model = ruleCall($this->scene, 'Nabídky urguj po třech dnech.', ['kind' => 'free', 'sentence' => 'Nabídky urguj po třech dnech.', 'scope' => 'company']);
    [$text, $error] = ruleResult($model);
    [$listing, $instruction] = explode("\n\n", $text, 2);
    $inForce = json_decode($listing, true, flags: JSON_THROW_ON_ERROR)['body']['in_force'];

    expect([$instruction, $error])->toBe([ProposeRuleTool::SAME_SCOPE, false])
        ->and($inForce)->toHaveCount(1)
        ->and($inForce[0])->toMatchArray(['id' => $old, 'sentence' => OFFERS])
        ->and($inForce[0]['valid_from'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+0[12]:00$/')
        ->and(ruleCards($this->scene))->toBe([]);
});

it('výpis platných dohod na rozsahu je od novější a nese jen ten rozsah', function () {
    $older = Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, OFFERS));
    $newer = Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, 'Faktury připomínej tři dny po splatnosti.'));
    Rules::id(Rules::agree($this->scene->company, 'free', 'person', $this->scene->customerId, 'Novákovi volej odpoledne.'));

    $model = ruleCall($this->scene, 'Nabídky urguj po třech dnech.', ['kind' => 'free', 'sentence' => 'Nabídky urguj po třech dnech.', 'scope' => 'company']);
    $inForce = json_decode(explode("\n\n", ruleResult($model)[0], 2)[0], true, flags: JSON_THROW_ON_ERROR)['body']['in_force'];

    expect(array_column($inForce, 'id'))->toBe([$newer, $older]);
});

// Review #1265 kolo 2 L1: tón platí vždy jen jeden; `none` by starý tón bez řečí vystřídal, proto výpis a nahrazení.
it('tón se supersedes none na rozsahu s tónem kartu nezaloží: Bára dostane výpis a pokyn nahradit', function () {
    $old = Rules::id(Rules::agree($this->scene->company, 'tone', 'company', null, 'Zákazníkům tykám.'));

    $model = ruleCall($this->scene, 'Zákazníkům vykej.', ['kind' => 'tone', 'sentence' => 'Zákazníkům vykám.', 'scope' => 'company', 'supersedes' => ProposeRuleTool::NO_REPLACEMENT]);
    [$text, $error] = ruleResult($model);
    [$listing, $instruction] = explode("\n\n", $text, 2);

    expect([$instruction, $error])->toBe([ProposeRuleTool::SAME_SCOPE_SINGLE, false])
        ->and(array_column(json_decode($listing, true, flags: JSON_THROW_ON_ERROR)['body']['in_force'], 'id'))->toBe([$old])
        ->and(ruleCards($this->scene))->toBe([]);
});

// Odvozený fake: id nahrazované dohody vezme Bára z výpisu platných dohod, který jí nástroj v tahu vrátil.
it('nahrazení: karta řekne, kterou dohodu nahrazuje; po „ano“ platí jen nová a odkazuje na starou', function () {
    $old = Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, OFFERS));
    $input = ['kind' => 'free', 'sentence' => 'Nabídky urguj po třech dnech.', 'scope' => 'company', 'about_price_or_discount' => false];

    TradesmanTurns::ask($this->scene, 'Nabídky urguj po třech dnech.', [
        Reply::withToolCall(ProposeRuleTool::NAME, $input, id: 'call_rule'),
        fn (Prompt $prompt) => Reply::withToolCall(ProposeRuleTool::NAME, [...$input, 'supersedes' => Rules::listed(ReplyTurns::lastResult($prompt))[0]], id: 'call_rule_again'),
        Reply::withText('Potvrď to na kartě a budu se tím řídit.'),
    ]);
    Turns::drainEvents();
    $card = ruleCards($this->scene)[0];
    ruleAnswer($this->scene, 'approve');

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „Nabídky urguj po třech dnech.“ Nahradí dohodu „'.OFFERS.'“ Platí pro: celá firma.')
        ->and($card['payload']['command']['input']['supersedes'])->toBe($old)
        ->and(Rules::allInEffect($this->scene->company, 'free', new RuleTarget))->toBe([['company', 'Nabídky urguj po třech dnech.', 'agreement']])
        ->and(storedRules($this->scene)[1])->toMatchArray(['canonical_sentence' => 'Nabídky urguj po třech dnech.', 'supersedes_id' => $old]);
});

it('supersedes none: nová dohoda vedle staré, karta bez nahrazení a po „ano“ platí obě', function () {
    Rules::id(Rules::agree($this->scene->company, 'free', 'company', null, OFFERS));

    ruleCall($this->scene, 'Faktury připomínej tři dny po splatnosti.', ['kind' => 'free', 'sentence' => 'Faktury připomínej tři dny po splatnosti.', 'scope' => 'company', 'supersedes' => ProposeRuleTool::NO_REPLACEMENT]);
    $card = ruleCards($this->scene)[0];
    ruleAnswer($this->scene, 'approve');

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „Faktury připomínej tři dny po splatnosti.“ Platí pro: celá firma.')
        ->and($card['payload']['command']['input'])->not->toHaveKey('supersedes')
        ->and(Rules::allInEffect($this->scene->company, 'free', new RuleTarget))->toHaveCount(2);
});

it('nahradit jde jen platnou dohodu firmy téhož druhu na stejném rozsahu', function (Closure $superseded) {
    $model = ruleCall($this->scene, 'Nabídky urguj po třech dnech.', ['kind' => 'free', 'sentence' => 'Nabídky urguj po třech dnech.', 'scope' => 'company', 'supersedes' => ruleRefused($superseded($this->scene))]);

    expect(ruleResult($model))->toBe(['Nic se nenavrhlo: Nahradit jde jen dohodu, která na stejném rozsahu platí a je stejného druhu.', true])
        ->and(ruleCards($this->scene))->toBe([]);
})->with([
    'jiný rozsah' => [fn (Appointments $s) => Rules::id(Rules::agree($s->company, 'free', 'person', $s->customerId, 'Novákovi volej odpoledne.'))],
    'jiný druh' => [fn (Appointments $s) => Rules::id(Rules::agree($s->company, 'tone', 'company', null, 'Zákazníkům tykám.'))],
    'jiná firma' => [fn () => Rules::id(Rules::agree(Companies::create('Svoboda stavby'), 'free', 'company', null, OFFERS))],
    'neexistující' => [fn () => 'neni-to-id'],
]);

it('nahradit nejde dohodu jiného člověka, i když je rozsah stejného typu', function () {
    $other = ruleRefused(Rules::id(Rules::agree($this->scene->company, 'free', 'person', $this->scene->customerId, 'Novákovi volej odpoledne.')));
    $svoboda = rulePerson(People::create($this->scene->company, 'Petr Svoboda', '+420602111222'));

    $model = ruleCall($this->scene, 'Svobodovi volej ráno.', ['kind' => 'free', 'sentence' => 'Svobodovi volej ráno.', 'scope' => 'person', 'scope_id' => $svoboda, 'supersedes' => $other]);

    expect(ruleResult($model))->toBe(['Nic se nenavrhlo: Nahradit jde jen dohodu, která na stejném rozsahu platí a je stejného druhu.', true])
        ->and(ruleCards($this->scene))->toBe([]);
});

it('obnovený tah vrátí text karty, kterou založilo totéž volání: přes bránu i v nástroji; cizí karta se nepřimíchá (#1696)', function () {
    $said = (string) Str::uuid7();
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => OFFERS], entryId: $said);
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, $said, 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $this->scene->workerId));
    $call = new ToolCall('call_rule', ProposeRuleTool::NAME, (string) json_encode(['about_price_or_discount' => false, 'kind' => 'free', 'sentence' => OFFERS, 'scope' => 'company']));
    $gate = fn () => app(ProposeDecision::class)->apply($call, $run, new GateVerdict(ProposeDecision::NAME));

    $first = $gate();
    Turns::drainEvents();
    // Jiná karta v téže firmě: výsledek obnoveného tahu ji nesmí převzít.
    ruleCall($this->scene, 'Zákazníkům tykej.', ['kind' => 'free', 'sentence' => 'Zákazníkům tykej.', 'scope' => 'company']);
    $again = $gate();
    $direct = app(ProposeRuleTool::class)->run($call, $run);
    $card = array_values(array_filter(ruleCards($this->scene), fn (array $card) => $card['payload']['command']['input']['sentence'] === OFFERS))[0];

    expect(ruleCards($this->scene))->toHaveCount(2)
        ->and($first->text)->toBe(CardInResults::said($card['payload']['text']))
        ->and([$again->text, $again->isError, $again->proposalId])->toBe([$first->text, false, $first->proposalId])
        ->and([$direct->text, $direct->isError, $direct->proposalId])->toBe([$first->text, false, $first->proposalId]);
});
