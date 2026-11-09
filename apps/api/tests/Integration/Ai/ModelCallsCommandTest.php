<?php

use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Role;
use App\Domain\Ai\Text;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Ai\Usage;
use App\Support\Database\NulInJsonb;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Roles;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\ModelCallRecords;

/*
 * Příkaz `model:calls` (#411): přehled posledních volání napříč firmami bez obsahu a jedno
 * volání celé, čtené pod RLS firmy záznamu. Záznam se commituje vlastním spojením, proto Integration.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    [$this->a, $this->b] = Companies::two();
    config(['ai.model' => 'claude-haiku-5-5']);
});

/**
 * @param  array<string, mixed>  $arguments
 * @return array{int, string}
 */
function modelCalls(array $arguments = []): array
{
    $status = Artisan::call('model:calls', $arguments);

    return [$status, Artisan::output()];
}

it('vypíše poslední volání napříč firmami bez obsahu, s filtrem podle účelu a firmy', function () {
    FakeModel::swap(array_fill(0, 3, Reply::withText('Dobrý den.', new Usage(inputTokens: 1000, outputTokens: 200))));
    $a = callModelFor($this->a, ModelCallRecords::prompt('dotaz A', Prompt::PURPOSE_TURN))->callId;
    $b = ModelCallRecords::callFor($this->b, 'dotaz B')->callId;
    $eval = ModelCallRecords::callEval('dotaz eval')->callId;

    [$status, $all] = modelCalls();
    [, $ofA] = modelCalls(['--company' => $this->a->id]);
    [, $evals] = modelCalls(['--purpose' => Prompt::PURPOSE_EVAL]);

    expect($status)->toBe(0)
        ->and($all)->toContain($a)->toContain($b)->toContain($eval)
        ->toContain($this->a->id)->toContain($this->b->id)
        ->toContain('claude-haiku-5-5')->toContain('1000/200')->toContain('0.000200')->toContain(Prompt::PURPOSE_TURN)
        ->not->toContain('dotaz')->not->toContain('Dobrý den')
        ->and($ofA)->toContain($a)->not->toContain($b)->not->toContain($eval)
        ->and($evals)->toContain($eval)->not->toContain($a)->not->toContain($b);
});

it('ukáže jedno volání celé a čitelně: systém, nástroje, zprávy, výsledky nástrojů a odpověď', function () {
    FakeModel::swap([Reply::withText('Předám to panu Hájkovi.')]);
    $prompt = new Prompt(
        system: 'Jsi parťák řemeslníka.',
        messages: [
            Message::user('Kape mi baterie.'),
            new Message(Role::Assistant, [new Text('Podívám se.'), new ToolCall('call_1', 'lookup', '{"day":"thursday"}')]),
            Message::toolResults(new ToolResult('call_1', 'Ve čtvrtek volno od 10:00.')),
        ],
        purpose: Prompt::PURPOSE_TURN,
        tools: [new Tool('lookup', 'Najde volný termín.', '{"type":"object","properties":{"day":{"type":"string"}}}')],
    );
    $id = callModelFor($this->a, $prompt)->callId;

    [$status, $output] = modelCalls(['id' => $id]);

    expect($status)->toBe(0)
        ->and($output)->toContain("Volání modelu {$id}")->toContain('Firma: '.$this->a->id)->toContain('Účel: turn')
        ->toContain('Jsi parťák řemeslníka.')
        ->toContain('name: lookup')->toContain('description: Najde volný termín.')
        ->toContain('[text] text: Kape mi baterie.')
        ->toContain('[tool_call]')->toContain('{"day":"thursday"}')
        ->toContain('[tool_result]')->toContain('Ve čtvrtek volno od 10:00.')
        ->toContain('Předám to panu Hájkovi.')
        ->toContain('Útrata:');
});

it('v detailu označí zahozenou odpověď a zobrazí důvod na řádku Chyba', function () {
    FakeModel::swap([Reply::withText("Odpo\0věď")]);

    expect(fn () => ModelCallRecords::callFor($this->a, 'Dotaz'))->toThrow(ModelFailed::class, NulInJsonb::REASON);

    [$status, $output] = modelCalls(['id' => ModelCallRecords::all()->sole()->id]);

    expect($status)->toBe(0)
        ->and($output)->toContain('(odpověď přišla a byla zahozena)')
        ->toContain('Chyba: '.NulInJsonb::REASON)
        ->not->toContain('(žádná nepřišla)');
});

it('čte jen pod RLS firmy záznamu: cizí firma ho nenajde, eval bez firmy neukáže a nic nesmaže', function () {
    FakeModel::swap([Reply::withText('Dobrý den.'), Reply::withText('Eval.')]);
    $a = ModelCallRecords::callFor($this->a, 'dotaz A')->callId;
    $eval = ModelCallRecords::callEval('dotaz eval')->callId;

    [$foreign, $foreignOutput] = modelCalls(['id' => $a, '--company' => $this->b->id]);
    [$evalStatus, $evalOutput] = modelCalls(['id' => $eval]);
    [$invalid, $invalidOutput] = modelCalls(['id' => 'nejde-o-uuid']);

    expect($foreign)->toBe(1)
        ->and($foreignOutput)->toContain('neexistuje u firmy '.$this->b->id)->not->toContain('dotaz A')
        ->and($evalStatus)->toBe(1)
        ->and($evalOutput)->toContain('eval bez firmy')->not->toContain('dotaz eval')
        ->and($invalid)->toBe(1)
        ->and($invalidOutput)->toContain('ID záznamu má být UUID')
        ->and(ModelCallRecords::all())->toHaveCount(2);
});

it('detail čte pod RLS: mimo kontext firmy ani v kontextu cizí firmy záznam nevidí', function () {
    FakeModel::swap([Reply::withText('Dobrý den.')]);
    $id = ModelCallRecords::callFor($this->a, 'dotaz A')->callId;

    expect(ModelCalls::stored($id))->toBeNull()
        ->and(CompanyContext::run($this->b->id, fn () => ModelCalls::stored($id)))->toBeNull()
        ->and(CompanyContext::run($this->a->id, fn () => ModelCalls::stored($id))['request']['messages'][0]['content'][0]['text'] ?? null)->toBe('dotaz A');
});

it('přehled napříč firmami je úzká funkce: security definer, spustí ji jen aplikace', function () {
    $function = 'model_call_overview(uuid,text,uuid,integer)';
    $executes = fn (string $role) => DB::scalar('select has_function_privilege(?, ?, ?)', [$role, $function, 'execute']);

    expect($executes(Roles::RETENTION))->toBeFalse()
        ->and($executes(Roles::APP))->toBeTrue()
        ->and(DB::scalar('select prosecdef from pg_proc where oid = ?::regprocedure', [$function]))->toBeTrue();
});

it('na výstupu nejsou klíče žádného poskytovatele ani hlavičky autorizace', function (string $key) {
    config([$key => 'tajny-klic-411-'.$key]);
    $secret = 'tajny-klic-411-'.$key;
    FakeModel::swap([fn () => throw ModelFailed::because("HTTP 401: klíč {$secret} neplatí; authorization: Bearer docasny-token-411")]);
    try {
        callModelFor($this->a, ModelCallRecords::prompt("Mám klíč {$secret}?"));
    } catch (ModelFailed $e) {
        $id = $e->callId;
    }

    [$status, $output] = modelCalls(['id' => $id ?? '']);

    expect($status)->toBe(0)
        // Chyba je bez tajemství už v tabulce: po výměně klíče by ho redakce při čtení nepoznala.
        ->and(ModelCallRecords::all()->sole()->error)->toBe('HTTP 401: klíč [skryto] neplatí; authorization: Bearer [skryto]')
        ->and($output)->not->toContain($secret)->not->toContain('docasny-token-411')
        ->toContain('Chyba: HTTP 401: klíč [skryto] neplatí; authorization: Bearer [skryto]')
        ->toContain('Mám klíč [skryto]?')
        ->toContain('(žádná nepřišla)');
})->with(['ai.anthropic.api_key', 'ai.azure.api_key', 'ai.mistral.api_key']);
