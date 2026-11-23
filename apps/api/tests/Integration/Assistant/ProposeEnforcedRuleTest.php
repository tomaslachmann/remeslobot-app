<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rules\RuleTarget;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Zápis vynucené dohody větou (#260 b3) přes šev tahu s fake modelem: řemeslník řekne větu, Bára zavolá `propose_rule`
 * s druhem a parametry (`params`), kód je ověří a kanonickou větu karty složí druh. Dohoda vznikne až po „ano“.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Panu Novákovi sama nepiš o penězích“ (člověk, `forbids` a `money`) | karta „Sama nezahajuj zprávy o penězích.“ pro Nováka; po „ano“ zákaz s parametry |
 * | „Porady dělej v šest a v pět“ (`briefing_time`, celá firma) | karta „Poradu máme ráno v 6:00 a večer v 17:00.“; po „ano“ platí |
 * | zákaz na zakázce (rozsah zakázky se od #260 b2 vynucuje) | karta pro zakázku |
 * | parametry, které druh nepřijme (bez `forbids`), nebo žádné | karta nevznikne, Bára dostane proč |
 * | parametr jiného druhu (`morning` u `never_initiate`), parametry u volné věty | nepoužijí se, karta vznikne |
 * | na rozsahu platí zákaz téhož tématu | výpis s ID a pokyn nahradit, karta nevznikne |
 * | na rozsahu platí zákaz jiného tématu | karta vznikne, oba platí vedle sebe |
 * | nahrazení staršího zákazu téhož tématu | karta řekne, co nahrazuje; po „ano“ platí jen nový |
 * | schéma nástroje | `params` s vlastnostmi obou druhů a pokynem doptat se na nejasnou větu |
 *
 * Že model větu do parametrů převede správně a na nejasnou se zeptá, měří eval (TODO(#746)).
 */

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

const NO_MONEY = 'Sama nezahajuj zprávy o penězích.';

/** Řemeslník řekne `$said` a Bára zavolá `propose_rule` s `$input`. */
function enforcedCall(Appointments $scene, string $said, array $input): FakeModel
{
    $model = TradesmanTurns::ask($scene, $said, [Reply::withToolCall(ProposeRuleTool::NAME, ['about_price_or_discount' => false, ...$input], id: 'call_rule'), Reply::withText('Potvrď to na kartě.')]);
    Turns::drainEvents();

    return $model;
}

/** @return list<array{id: string, payload: array<string, mixed>}> karty dohod firmy */
function enforcedCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [AgreeRuleCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'payload' => json_decode($card->payload, true)])->all());
}

function enforcedApprove(Appointments $scene): void
{
    Proposals::answer($scene->company, $scene->workerId, enforcedCards($scene)[0]['id'], ['decision' => 'approve']);
    Turns::drainEvents();
}

/** Volání `propose_rule` přímo, mimo schéma vstupu, v tahu rozhovoru s řemeslníkem. */
function enforcedDefer(Appointments $scene, array $input): Deferral|ToolOutcome
{
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($scene->company->id, $scene->workerId));

    return app(ProposeRuleTool::class)->defer(new ToolCall('call_direct', ProposeRuleTool::NAME, json_encode(['about_price_or_discount' => false, ...$input], JSON_THROW_ON_ERROR)), $run);
}

it('„Panu Novákovi sama nepiš o penězích“: karta s kanonickou větou, po „ano“ zákaz s parametry', function () {
    $novak = People::create($this->scene->company, 'Jan Novák', '+420777888999');

    enforcedCall($this->scene, 'Panu Novákovi sama nepiš o penězích.', ['kind' => 'never_initiate', 'sentence' => 'Panu Novákovi sama nepiš o penězích.', 'scope' => 'person', 'scope_id' => $novak, 'params' => ['forbids' => true, 'topic' => 'money']]);
    $card = enforcedCards($this->scene)[0];
    enforcedApprove($this->scene);
    $rule = Rules::inEffect($this->scene->company, 'never_initiate', Rules::customer($novak));

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „'.NO_MONEY.'“ Platí pro: Jan Novák, +420 777 888 999.')
        ->and($card['payload']['command']['input']['params'])->toEqual(['forbids' => true, 'topic' => 'money'])
        ->and([$rule?->sentence, $rule?->params])->toEqual([NO_MONEY, ['forbids' => true, 'topic' => 'money']]);
});

it('„Porady dělej v šest a v pět“: čas porad pro celou firmu', function () {
    enforcedCall($this->scene, 'Porady dělej v šest a v pět.', ['kind' => 'briefing_time', 'sentence' => 'Porady v šest a v pět.', 'scope' => 'company', 'params' => ['morning' => '06:00', 'evening' => '17:00']]);
    $card = enforcedCards($this->scene)[0];
    enforcedApprove($this->scene);

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „Poradu máme ráno v 6:00 a večer v 17:00.“ Platí pro: celá firma.')
        ->and(Rules::inEffect($this->scene->company, 'briefing_time', new RuleTarget)?->params)->toEqual(['morning' => '06:00', 'evening' => '17:00']);
});

it('zákaz na zakázce jde navrhnout: rozsah zakázky se vynucuje', function () {
    $job = Jobs::create($this->scene->company, $this->scene->customerId);

    $outcome = enforcedDefer($this->scene, ['kind' => 'never_initiate', 'sentence' => 'Na té zakázce nepiš.', 'scope' => 'job', 'scope_id' => $job, 'params' => ['forbids' => true]]);

    expect($outcome)->toBeInstanceOf(Deferral::class)
        ->and($outcome->summary)->toStartWith('Mám se tím řídit? „Sama nezahajuj zprávy.“ Platí pro: zakázka');
});

it('parametry, které druh nepřijme, ani žádné kartu nezaloží a Bára dostane proč', function (array $params) {
    $outcome = enforcedDefer($this->scene, ['kind' => 'never_initiate', 'sentence' => 'Zákazníkům nepiš.', 'scope' => 'company', ...$params]);

    expect($outcome)->toBeInstanceOf(ToolOutcome::class)
        ->and($outcome->text)->toContain('forbids')
        ->and(enforcedCards($this->scene))->toBe([]);
})->with([
    'bez forbids' => [['params' => ['topic' => 'money']]],
    'bez parametrů' => [[]],
]);

it('parametr jiného druhu se nepoužije a volná věta parametry nedostane', function (array $input, ?array $params) {
    $outcome = enforcedDefer($this->scene, ['scope' => 'company', ...$input]);

    expect($outcome)->toBeInstanceOf(Deferral::class)
        ->and($outcome->command->input['params'] ?? null)->toBe($params);
})->with([
    'čas porady u zákazu' => [['kind' => 'never_initiate', 'sentence' => 'Nepiš.', 'params' => ['forbids' => true, 'morning' => '06:00', 'topic' => null]], ['forbids' => true]],
    'volná věta' => [['kind' => 'free', 'sentence' => 'Nabídky urguj po pěti dnech.', 'params' => ['forbids' => true]], null],
]);

it('na rozsahu platí zákaz téhož tématu: výpis a pokyn nahradit; zákaz jiného tématu kartu nezastaví', function (string $topic, bool $listed) {
    $old = Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'company', null, 'x', ['forbids' => true, 'topic' => 'money']));

    $outcome = enforcedDefer($this->scene, ['kind' => 'never_initiate', 'sentence' => 'Nepiš.', 'scope' => 'company', 'params' => ['forbids' => true, 'topic' => $topic]]);

    expect($outcome instanceof ToolOutcome)->toBe($listed)
        ->and($listed ? [str_contains($outcome->text, $old), str_ends_with($outcome->text, ProposeRuleTool::SAME_SCOPE_SINGLE)] : [$outcome->summary])
        ->toBe($listed ? [true, true] : ['Mám se tím řídit? „Sama nezahajuj zprávy o termínech.“ Platí pro: celá firma.']);
})->with([
    'téže oblasti' => ['money', true],
    'jiné oblasti' => ['appointments', false],
]);

it('nahrazení staršího zákazu téhož tématu: karta řekne, co nahrazuje, po „ano“ platí jen nový', function () {
    $old = Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'company', null, 'x', ['forbids' => true, 'topic' => 'money']));

    enforcedCall($this->scene, 'O penězích klidně piš.', ['kind' => 'never_initiate', 'sentence' => 'O penězích klidně piš.', 'scope' => 'company', 'supersedes' => $old, 'params' => ['forbids' => false, 'topic' => 'money']]);
    $card = enforcedCards($this->scene)[0];
    enforcedApprove($this->scene);

    expect($card['payload']['text'])->toBe('Mám se tím řídit? „Sama zprávy o penězích zahajovat smíš.“ Nahradí dohodu „'.NO_MONEY.'“ Platí pro: celá firma.')
        ->and(Rules::allInEffect($this->scene->company, 'never_initiate', new RuleTarget))->toBe([['company', 'Sama zprávy o penězích zahajovat smíš.', 'agreement']]);
});

it('schéma nabízí params s vlastnostmi obou druhů a pokynem doptat se na nejasnou větu', function () {
    $schema = json_decode(app(TurnTools::class)->get(ProposeRuleTool::NAME)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect(array_keys($schema['properties']['params']['properties']))->toBe(['forbids', 'topic', 'morning', 'evening'])
        ->and($schema['properties']['params']['properties']['topic']['enum'])->toBe(['appointments', 'money', 'messages'])
        ->and($schema['properties']['params']['description'])->toContain('never_initiate, briefing_time')->toContain('zeptej se ho')
        ->and($schema['properties']['kind']['description'])->toContain('money = zprávy o penězích');
});
