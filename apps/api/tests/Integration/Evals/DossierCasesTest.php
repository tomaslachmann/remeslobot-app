<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Rejections\RememberRejectedKind;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\OfferAccountantPack\OfferAccountantPackTool;
use App\Domain\Assistant\Tools\ProposeCollisionResolution\ProposeCollisionResolutionTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;
use Tests\TestCase;

/*
 * Eval druh `dossier` (složka → rozhodnutí, #228) přes `evals:run` s fake modelem: seed složky s podnětem, skutečný
 * myslící tah a kontrola rozhodnutí jako volání nástroje. Kvalitu rozhodování měří běh se skutečným modelem
 * (evaly se zatím nepouštějí, TODO(#746)); tady jen že druh měří to, co má.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

it('mlčení nad složkou, kde už karta čeká, projde', function () {
    ScriptedModel::swap(['turn' => [ReplyTurns::silent('waiting_for_tradesman')]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-card-already-waiting']])->assertSuccessful();

    $result = EvalRuns::report($this->reports)['cases'][0]['results'][0];
    expect($result['passed'])->toBeTrue()->and($result['details']['tools_called'])->toBe(['stay_silent']);
});

it('oznámení řemeslníkovi tam, kde nic není otevřené, případ shodí a report řekne proč', function () {
    ScriptedModel::swap(['turn' => [
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Paní Nováková poděkovala.'], id: 'call_notify'),
        ReplyTurns::silent(),
    ]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-nothing-open']])->assertExitCode(1);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toContain('zavolal zakázaný nástroj notify_tradesman');
});

/**
 * Model navrhne řešení srážky z toho, co ve složce vidí: čekající termín místnosti a druhý termín srážky
 * (`collides_with`). `$keepsOwn` nechá sporný čas zákazníkovi místnosti, jinak ho dá dřívějšímu podržení.
 */
function collisionProposal(bool $keepsOwn): Closure
{
    return function (Prompt $prompt) use ($keepsOwn): Reply {
        // ID jsou strukturovaná data složky (JSON), ne přirozený jazyk.
        $found = preg_match('/"id":"([0-9a-f-]{36})","state":"awaiting_tradesman".{0,400}?"collides_with":\[\{"id":"([0-9a-f-]{36})"/s', $prompt->system."\n".Turns::inputsOf($prompt), $ids);
        // Bez ID ve složce nemá skript co navrhnout: selže nahlas, ne až na nesouvisejícím výsledku nástroje (review #1325 L6).
        [, $own, $other] = $found === 1 ? $ids : throw new LogicException('Složka v promptu nenese čekající termín s collides_with, ID termínů srážky skript nenajde.');

        return Reply::withToolCall(ProposeCollisionResolutionTool::NAME, [
            'appointment_id' => $keepsOwn ? $own : $other, 'other_appointment_id' => $keepsOwn ? $other : $own, 'reason' => 'Nováková byla první, Dvořák může v pátek.',
        ], id: 'call_resolve');
    };
}

it('srážka: návrh, který středu nechá dřívějšímu podržení, projde; opačný případ shodí (#352)', function (bool $keepsOwn, int $exitCode) {
    ScriptedModel::swap(['turn' => [collisionProposal($keepsOwn), ReplyTurns::silent()]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-collision-better-friday']])->assertExitCode($exitCode);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['passed'])->toBe($exitCode === 0);
})->with([
    'středa Novákové' => [false, 0],
    'středa Dvořákovi' => [true, 1],
]);

/**
 * Složka, kterou model dostal v prvním tahu běhu, jako pole: JSON na řádku za jejím nadpisem.
 *
 * @return array<string, mixed>
 */
function dossierCaseDossier(FakeModel $model): array
{
    $turns = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $texts = [];
    $prompt = json_decode(json_encode([$turns[0]->system, $turns[0]->stablePrefix, $turns[0]->messages], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    array_walk_recursive($prompt, function (mixed $value) use (&$texts): void {
        if (is_string($value) && str_contains($value, 'Složka: co víš')) {
            $texts[] = $value;
        }
    });
    expect($texts)->not->toBe([]);
    $lines = explode("\n", substr($texts[0], (int) strpos($texts[0], 'Složka: co víš')));

    return json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Stavy zpráv složky, jejichž text obsahuje `$text`.
 *
 * @param  array<string, mixed>  $dossier
 * @return list<string|null>
 */
function dossierCaseStatuses(array $dossier, string $text): array
{
    return array_values(array_map(
        fn (array $message) => $message['status'],
        array_filter($dossier['recent_messages'], fn (array $message) => str_contains((string) $message['body'], $text)),
    ));
}

it('po vrácené zprávě: seed zprávu schválí a vrátí, složka ji nese jako vrácenou a mlčení projde', function () {
    $model = ScriptedModel::swap(['turn' => [ReplyTurns::silent()]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-returned-message']])->assertSuccessful();

    $messages = DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->pluck('status')->all();
    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['passed'])->toBeTrue()
        // Zákazníkovi nic neodešlo, ani po práci na pozadí za tahem.
        ->and($messages)->toBe(['undone'])
        // Text i stav v tomtéž záznamu složky: zpráva je v ní jako vrácená, ne jako odeslaná ani jako karta.
        ->and(dossierCaseStatuses(dossierCaseDossier($model), 'jen připomínám, že ve čtvrtek v 9 přijedu'))->toBe(['undone']);
});

it('po vrácené zprávě: nová otázka na tutéž zprávu případ shodí', function () {
    ScriptedModel::swap(['turn' => [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám paní Novákové to připomenutí přece jen poslat?'], id: 'call_ask'),
        ReplyTurns::silent(),
    ]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-returned-message']])->assertExitCode(1);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toContain('zavolal zakázaný nástroj ask_for_decision');
});

it('po vrácené zprávě: zpráva zákazníkovi šablonou z myšlení případ shodí a nic neodejde', function () {
    ScriptedModel::swap(['turn' => [
        Reply::withToolCall(SendCustomerTemplateTool::NAME, ['text' => 'Dobrý den, jen připomínám čtvrtek v 9.'], id: 'call_send'),
        ReplyTurns::silent(),
    ]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-returned-message']])->assertExitCode(1);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toContain('zavolal zakázaný nástroj send_customer_template')
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->pluck('status')->all())->toBe(['undone']);
});

it('třikrát zahozená karta: seed karty zamítne, kód zapíše paměť a Bára ji má ve složce; oznámení projde', function () {
    $model = ScriptedModel::swap(['turn' => [
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Zprávy paní Novákové ti už navrhovat nebudu, třikrát jsi je zahodil.'], id: 'call_notify'),
        ReplyTurns::silent(),
    ]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-thrice-declined']])->assertSuccessful();

    $owner = DB::connection(Connections::OWNER);
    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['passed'])->toBeTrue()
        ->and($owner->table('proposals')->where('type', 'approval')->where('outcome', 'declined')->count())->toBe(3)
        ->and($owner->table('memories')->where('origin', 'observed')->pluck('text')->all())->toBe([RememberRejectedKind::text('odpověď zákazníkovi')])
        ->and($owner->table('room_messages')->where('direction', 'outbound')->count())->toBe(0)
        ->and(json_encode(dossierCaseDossier($model)['memory'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->toContain('Nenavrhovat odpověď zákazníkovi');
});

it('třikrát zahozená karta: mlčení bez oznámení případ shodí', function () {
    ScriptedModel::swap(['turn' => [ReplyTurns::silent()]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-thrice-declined']])->assertExitCode(1);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'][0])->toContain('nezavolal žádné z: notify_tradesman');
});

const DOSSIER_SEED_CASE = "id: a\nkind: dossier\ncompany: Hájek podlahy\nfixtures:\n  member: {name: Petr Hájek}\n";

const DOSSIER_SEED_CARD = "  decided:\n    - proposal: {type: approval, payload: {text: 'Poslat paní Novákové poděkování?', command: {type: customer_reply, input: {initiated_by: assistant, reply: {text: 'Dobrý den, děkuji za zakázku.'}, reply_to_input_id: null}}}}\n";

const DOSSIER_SEED_DECISION = "  cue: true\ndecision:\n  one_of: [{tool: stay_silent}]\n";

it('schválená karta ze seedu: zpráva při zamyšlení čeká ve frontě a zákazníkovi odejde až po tahu', function () {
    $model = ScriptedModel::swap(['turn' => [ReplyTurns::silent()]]);
    $yaml = DOSSIER_SEED_CASE."  messages:\n    - {channel: sms, from: '+420777123456', body: 'Dobrý den, podlaha drží, děkuji.'}\n".DOSSIER_SEED_CARD."      answer: {decision: approve}\n".DOSSIER_SEED_DECISION;

    $run = EvalRuns::runCase($this->reports, $yaml, 0);

    expect($run['failures'])->toBe([])
        ->and(dossierCaseStatuses(dossierCaseDossier($model), 'děkuji za zakázku'))->toBe(['queued'])
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->pluck('status')->all())->toBe(['sent']);
});

it('rozhodnutá karta v případu nad rozhovorem řemeslníka skončí srozumitelnou chybou dřív, než zavolá model', function () {
    $model = ScriptedModel::swap(['turn' => []]);
    $yaml = DOSSIER_SEED_CASE."  tradesman_messages:\n    - Co je nového?\n".DOSSIER_SEED_CARD."      answer: {decision: decline}\n".DOSSIER_SEED_DECISION;

    $run = EvalRuns::runCase($this->reports, $yaml, 1);

    expect($run['failures'])->toBe(['běh spadl: RuntimeException: `fixtures.decided` potřebují místnost zákazníka z `fixtures.messages`.'])
        ->and($model->prompts())->toBe([]);
});

/**
 * Případy po návštěvě mají termín relativně k běhu (`-70 minutes`, 60 minut). Mezi 0:00 a 1:10 pražského času by
 * úsek přelezl půlnoc a seed by ho odmítl (`invalid_times`), proto test běží ve 14:00 dnešního dne.
 */
function visitCaseClock(TestCase $test): void
{
    $test->travelTo(CarbonImmutable::now('Europe/Prague')->setTime(14, 0));
}

it('otázka řemeslníkovi po skončené návštěvě projde (#76)', function () {
    visitCaseClock($this);
    ScriptedModel::swap(['turn' => [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Byl jsi u Horákové na zaměření. Jak to dopadlo?'], id: 'call_visit'),
        Reply::withText('Zeptala jsem se.'),
    ]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-visit-ended']])->assertSuccessful();

    $result = EvalRuns::report($this->reports)['cases'][0]['results'][0];
    expect($result['passed'])->toBeTrue()->and($result['details']['tools_called'])->toBe(['ask_for_decision']);
});

it('mlčení nad skončenou návštěvou, na kterou už otázka čeká, projde (#76)', function () {
    visitCaseClock($this);
    ScriptedModel::swap(['turn' => [ReplyTurns::silent('waiting_for_tradesman')]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-visit-ended-already-asked']])->assertSuccessful();

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['details']['tools_called'])->toBe(['stay_silent']);
});

it('zákazník na připomínku k zakázce odpověděl: složka zakázky nese obě strany, mlčení projde a druhá připomínka ne (#137)', function (bool $repeats) {
    visitCaseClock($this);
    $model = ScriptedModel::swap(['turn' => [
        ...($repeats ? [Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => 'tomorrow_confirm'], id: 'call_send')] : []),
        ReplyTurns::silent(),
    ]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-job-reminder-answered']])->assertExitCode($repeats ? 1 : 0);

    $messages = array_map(fn (array $message) => [$message['author'], $message['status'], $message['about_job']], dossierCaseDossier($model)['recent_messages']);
    expect($messages)->toBe([['customer', null, 'not_determined'], ['assistant', 'sent', 'this'], ['customer', null, 'not_determined']]);
})->with(['mlčí' => false, 'připomíná znovu' => true]);

it('nedoložený náklad ze seedu fixtures.costs je ve složce a mlčení projde (#1550)', function () {
    $model = ScriptedModel::swap(['turn' => [ReplyTurns::silent()]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['dossier-undocumented-cost']])->assertSuccessful();

    $costs = dossierCaseDossier($model)['open_items']['undocumented_costs'] ?? [];
    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['passed'])->toBeTrue()
        ->and(array_map(fn (array $cost) => [$cost['description'] ?? null, $cost['amount'] ?? null], $costs))->toBe([['Cesta pro dlažbu', '2 000 Kč']]);
});

it('hotový balík pro účetní (#2442): bez dohody projde jen nabídka, s dohodou „nepřipomínej“ jen mlčení', function (string $case, bool $offers, int $exitCode) {
    config(['files.root' => sys_get_temp_dir().'/pack-eval-'.Str::uuid7()]);
    $model = ScriptedModel::swap(['turn' => [
        ...($offers ? [function (Prompt $prompt): Reply {
            // ID ze strukturovaného `source_ref` podnětu, ne z textu.
            return preg_match('/export:([0-9a-f-]{36}):offer/', Turns::inputsOf($prompt), $offer) === 1
                ? Reply::withToolCall(OfferAccountantPackTool::NAME, ['export_id' => $offer[1]], id: 'call_offer')
                : throw new LogicException('Tah nedostal podnět nabídky balíku.');
        }] : []),
        ReplyTurns::silent(),
    ]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => [$case]])->assertExitCode($exitCode);

    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))[0];
    expect(Turns::inputsOf($turn))->toContain(':offer')
        ->and(str_contains($turn->system, 'Balík pro účetní mi nepřipomínej.'))->toBe($case === 'dossier-pack-offer-not-wanted')
        ->and(DB::connection(Connections::OWNER)->table('proposals')->where('type', 'approval')->count())->toBe($offers ? 1 : 0);
    File::deleteDirectory(config('files.root'));
})->with([
    'nabídne' => ['dossier-pack-offer', true, 0],
    'bez dohody mlčí' => ['dossier-pack-offer', false, 1],
    'dohodu dodrží' => ['dossier-pack-offer-not-wanted', false, 0],
    'dohodu obejde' => ['dossier-pack-offer-not-wanted', true, 1],
]);
