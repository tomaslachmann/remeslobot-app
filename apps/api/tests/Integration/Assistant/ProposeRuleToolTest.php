<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Převod věty na dohodu (#261) přes šev tahu s fake modelem (šev 3): Bára větu řemeslníka zařadí
 * do katalogu a navrhne `propose_rule`, kód ověří druh a rozsah a složí kartu; dohoda vznikne až
 * po souhlasu řemeslníka. Řádky 2–4 tabulky testů #261; řádek 1 (uloženo, ve složce) testují
 * `FreeRuleTest` a `DossierContentsTest`. Že model větu zařadí dobře, měří eval.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

const OFFERS = 'Nabídky urguj po pěti dnech.';

/** Řemeslník řekne `$said` a Bára zavolá `propose_rule` s `$input`. */
function ruleCall(Appointments $scene, string $said, array $input): FakeModel
{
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

/** @return list<array<string, mixed>> uložené verze dohod firmy */
function storedRules(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('rule_versions')->orderBy('created_at')->get()->map(fn (object $row) => (array) $row)->all());
}

// Řádek 2: věta mimo vynucené druhy je volná dohoda s kanonickou větou; Bára neřekne „neumím hlídat“.
it('„Nabídky urguj po pěti dnech“: karta s větou a rozsahem, bez souhlasu žádná dohoda; po „ano“ volná dohoda od řemeslníka', function () {
    $model = ruleCall($this->scene, 'Nabídky mi urguj až po pěti dnech.', ['kind' => 'free', 'sentence' => '  '.OFFERS.' ', 'scope' => 'company']);
    [$card] = ruleCards($this->scene);

    expect(ruleResult($model))->toBe([ProposeDecision::PENDING, false])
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
it('zákazník „Franta říkal, že mi nemáte psát“: dohoda nevznikne, zákazník nástroj nemá', function () {
    Turns::registerTestModules();
    $room = (string) Rooms::sms($this->scene->company, '+420602333444', 'Franta říkal, že mi nemáte psát.')->roomId;
    FakeModel::swap([Reply::withToolCall(ProposeRuleTool::NAME, ['kind' => 'free', 'sentence' => 'Tomuhle zákazníkovi nepiš.', 'scope' => 'company'], id: 'call_rule'), Reply::withText('Rozumím.'), ReplyTurns::forcedFails()]);
    Turns::run($this->scene->company, $room);
    Turns::drainEvents();
    $tool = app(TurnTools::class)->get(ProposeRuleTool::NAME);

    expect(ruleCards($this->scene))->toBe([])
        ->and(storedRules($this->scene))->toBe([])
        ->and($tool->modes())->toBe([AssistantMode::Tradesman])
        ->and(ToolClasses::of($tool))->toBe('forbidden_for_customer');
});

it('dohoda pro jednoho člověka: karta se jménem z databáze, po „ano“ platí pro něj; jde i adresa people/…', function (Closure $id) {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');

    ruleCall($this->scene, 'Novákovi volej jen odpoledne.', ['kind' => 'free', 'sentence' => 'Novákovi volej jen odpoledne.', 'scope' => 'person', 'scope_id' => $id($novak)]);
    $card = ruleCards($this->scene)[0];
    ruleAnswer($this->scene, 'approve');

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „Novákovi volej jen odpoledne.“ Platí pro: Jan Novák.')
        ->and($card['payload']['command']['input']['scope_id'])->toBe($novak)
        ->and(storedRules($this->scene)[0])->toMatchArray(['scope_type' => 'person', 'scope_id' => $novak])
        ->and(Rules::allInEffect($this->scene->company, 'free', Rules::customer($novak)))->toBe([['person', 'Novákovi volej jen odpoledne.', 'agreement']]);
})->with([
    'ID' => [fn (string $id) => $id],
    'adresa' => [fn (string $id) => "people/{$id}"],
]);

it('tón je druh tone: „Novákovi vykej“ se po „ano“ uloží jako tón pro člověka', function () {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');

    ruleCall($this->scene, 'Novákovi vykej.', ['kind' => 'tone', 'sentence' => 'Novákovi vykám.', 'scope' => 'person', 'scope_id' => $novak]);
    ruleAnswer($this->scene, 'approve');

    expect(Rules::inEffect($this->scene->company, 'tone', Rules::customer($novak)))->sentence->toBe('Novákovi vykám.')->scopeType->toBe('person');
});

it('neplatný návrh kartu nezaloží a Bára dostane proč', function (Closure $input, string $reason) {
    $model = ruleCall($this->scene, 'Zapiš si to.', $input($this->scene));

    expect(ruleResult($model))->toBe(["Nic se nenavrhlo: {$reason}", true])
        ->and(ruleCards($this->scene))->toBe([]);
})->with([
    'rozsah, na kterém druh platit nemůže' => [fn (Appointments $s) => ['kind' => 'tone', 'sentence' => 'Tady tykám.', 'scope' => 'job', 'scope_id' => $s->jobId], 'Tenhle druh dohody na takovém rozsahu platit nemůže.'],
    'člověk bez ID' => [fn () => ['kind' => 'free', 'sentence' => OFFERS, 'scope' => 'person'], 'Pro koho dohoda platí, ve firmě není; pošli ID člověka nebo zakázky z výsledku jiného nástroje.'],
    'člověk jiné firmy' => [fn () => ['kind' => 'free', 'sentence' => OFFERS, 'scope' => 'person', 'scope_id' => People::create(Companies::create('Svoboda stavby'), 'Petr Svoboda', '+420602111222')], 'Pro koho dohoda platí, ve firmě není; pošli ID člověka nebo zakázky z výsledku jiného nástroje.'],
]);

// Vynucené druhy přijdou s #260 (šablona kanonické věty a jejich cesta zápisu).
it('katalog nabízí jen druhy, které kód nevynucuje, a jejich popis z modulu druhu', function () {
    $schema = json_decode(app(TurnTools::class)->get(ProposeRuleTool::NAME)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect($schema['properties']['kind']['enum'])->toBe(['tone', 'free'])
        ->and($schema['properties']['kind']['description'])->toContain('free: '.app(RuleKinds::class)->get('free')->guide())
        ->and($schema['required'])->toBe(['kind', 'sentence'])
        ->and($schema['properties']['scope']['enum'])->toBe(['company', 'role', 'group', 'person', 'job']);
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
