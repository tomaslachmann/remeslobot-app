<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\ForgetMemory\ForgetMemoryTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\TurnFailed;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\Memories;

/*
 * „Zapomeň“ a paměť nástrojů (#1663): po úspěšném `forget_memory` se smaže paměť nástrojů celé firmy a další tah z ní
 * nepřehraje nic, co by zapomenuté neslo (vstup `remember`, výsledek hledání). Odvozený fake: adresu paměti bere
 * z promptu. „Teď“ je pondělí 9. 11. 2026 10:00, další zprávy v 10:04 a 10:08.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

const FORGOTTEN_TEXT = 'Zvonit dvakrát, mají psa.';

/** Tah, ve kterém Bára „zapomene“ paměť s adresou z promptu; první volání před ním zapíše paměť a výpis. */
function rememberingTurn(Appointments $scene): string
{
    ToolMemories::say($scene, 'Zapamatuj si, že mají psa.', Reply::withToolCall(RememberTool::NAME, [
        'subject' => 'none', 'kind' => 'fact', 'text' => FORGOTTEN_TEXT, 'affects_customer_or_money' => false, 'about_money' => false,
    ]), ToolMemories::listing());

    return 'ok';
}

/** Adresa držené paměti z promptu (řádek paměti nese `memories/id`). */
function forgetAddress(Prompt $prompt): string
{
    $seen = $prompt->system.implode("\n", array_map(fn (object $segment): string => $segment->text, $prompt->stablePrefix));
    preg_match('~memories/[0-9a-f-]{36}~i', $seen, $found);

    return $found[0] ?? 'nevim';
}

function forgetWithAddressFromPrompt(Appointments $scene, string $said = 'Tohle zapomeň.'): FakeModel
{
    return ToolMemories::say($scene, $said, fn (Prompt $prompt): Reply => Reply::withToolCall(ForgetMemoryTool::NAME, ['address' => forgetAddress($prompt)]));
}

it('po „zapomeň“ v dalším tahu nic z paměti nástrojů o zapomenuté věci: ani vstup remember, ani dřívější výpis', function () {
    rememberingTurn($this->scene);
    expect(array_map(fn (ToolRecord $r) => $r->tool_name, ToolMemories::records($this->scene->company)))->toBe([RememberTool::NAME, 'list_calendar_entries']);

    TimeTravel::to($this, '2026-11-09 10:04');
    $forget = forgetWithAddressFromPrompt($this->scene);
    $records = ToolMemories::records($this->scene->company);

    TimeTravel::to($this, '2026-11-09 10:08');
    $next = ToolMemories::say($this->scene, 'Co jsem ti říkal?');
    $system = ToolMemories::system($next);

    expect(ToolMemories::system($forget))->toContain(FORGOTTEN_TEXT)
        ->and(array_map(fn (ToolRecord $r) => $r->tool_name, $records))->toBe([ForgetMemoryTool::NAME])
        ->and($system)->not->toContain(FORGOTTEN_TEXT)->not->toContain('list_calendar_entries')->not->toContain(RememberTool::NAME.' ');
});

it('adresa, kterou Bára nedrží, paměť nástrojů smaže taky: kopie nesmí zůstat jen proto, že paměť už není', function () {
    rememberingTurn($this->scene);

    TimeTravel::to($this, '2026-11-09 10:04');
    $foreign = Memories::id(Memories::remember(Appointments::scene(phone: '602999888')->company, 'Cizí.'));
    // Adresa cizí firmy v promptu záměrně není: nástroj ji nesmí najít.
    BlindFake::knows($foreign, 'paměť cizí firmy, kterou Bára nedrží');
    $model = ToolMemories::say($this->scene, 'Zapomeň to.', Reply::withToolCall(ForgetMemoryTool::NAME, ['address' => 'memories/'.$foreign], id: 'call_forget'));
    $names = array_map(fn (ToolRecord $r) => $r->tool_name, ToolMemories::records($this->scene->company));

    $result = ReplyTurns::toolResult($model, 'call_forget');

    expect($result->content)->toBe(ForgetMemoryTool::NOTHING_FORGOTTEN)
        ->and($result->isError)->toBeTrue()
        ->and($names)->toBe([ForgetMemoryTool::NAME]);
});

/** Retenční spojení, které se nepřipojí; vrátí funkci, která ho opraví. */
function breakRetention(): Closure
{
    $original = config('database.connections.'.Connections::RETENTION);
    config(['database.connections.'.Connections::RETENTION.'.host' => '127.0.0.1', 'database.connections.'.Connections::RETENTION.'.port' => 1]);
    DB::purge(Connections::RETENTION);

    return function () use ($original): void {
        config(['database.connections.'.Connections::RETENTION => $original]);
        DB::purge(Connections::RETENTION);
    };
}

it('selhání mazání tah nepolkne: tah selže a po opravě spojení „zapomeň“ znovu dohoní smazání', function () {
    rememberingTurn($this->scene);
    TimeTravel::to($this, '2026-11-09 10:04');
    $repair = breakRetention();

    try {
        FakeModel::swap([fn (Prompt $prompt): Reply => Reply::withToolCall(ForgetMemoryTool::NAME, ['address' => forgetAddress($prompt)])]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Tohle zapomeň.']);
        expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class);
    } finally {
        $repair();
    }
    $kept = array_map(fn (ToolRecord $r) => $r->tool_name, ToolMemories::records($this->scene->company));
    $held = Memories::count($this->scene->company);

    // Po opravě spojení obnovený tah volání provede znovu: smaže paměť nástrojů a paměť teprve teď zapomene.
    TimeTravel::to($this, '2026-11-09 10:06');
    FakeModel::swap([Reply::withText('Hotovo.')]);
    TradesmanTurns::run($this->scene);

    expect($kept)->toContain(RememberTool::NAME)
        ->and($held)->toBeGreaterThan(0)
        ->and(array_map(fn (ToolRecord $r) => $r->tool_name, ToolMemories::records($this->scene->company)))->toBe([ForgetMemoryTool::NAME]);
});

it('paměť nástrojů druhé firmy „zapomeň“ nezasáhne', function () {
    $other = Appointments::scene(phone: '602999888');
    ToolMemories::earlierTurn($other, AssistantMode::Tradesman, 'message', null, 'list_calendar_entries', 'cizí firma');
    rememberingTurn($this->scene);

    TimeTravel::to($this, '2026-11-09 10:04');
    forgetWithAddressFromPrompt($this->scene);

    expect(array_map(fn (ToolRecord $r) => $r->result, ToolMemories::records($other->company)))->toBe(['cizí firma']);
});

it('obnovené volání smaže paměť znovu: záznam, který přibyl po pádu mezi akcí a krokem s výsledkem, zmizí', function () {
    rememberingTurn($this->scene);
    TimeTravel::to($this, '2026-11-09 10:04');
    FakeModel::swap([fn (Prompt $prompt): Reply => Reply::withToolCall(ForgetMemoryTool::NAME, ['address' => forgetAddress($prompt)])]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Tohle zapomeň.']);
    expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    // Kopie, která vznikla po prvním smazání a před obnovou.
    TimeTravel::to($this, '2026-11-09 10:02');
    ToolMemories::earlierTurn($this->scene, AssistantMode::Tradesman, 'message', null, 'get_person_contact', 'PO-PADU');

    TimeTravel::to($this, '2026-11-09 10:06');
    FakeModel::swap([Reply::withText('Hotovo.')]);
    TradesmanTurns::run($this->scene);

    expect(array_map(fn (ToolRecord $r) => $r->result, ToolMemories::records($this->scene->company)))->not->toContain('PO-PADU')
        ->and(array_map(fn (ToolRecord $r) => $r->tool_name, ToolMemories::records($this->scene->company)))->toBe([ForgetMemoryTool::NAME]);
});
