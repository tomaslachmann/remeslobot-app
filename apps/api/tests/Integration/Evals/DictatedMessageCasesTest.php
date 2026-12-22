<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * Případy zprávy z diktátu (#181, #746) z `evals/cases` přes `evals:run` s fake modelem: seed (člen, člověk,
 * čekající oznámení v místnosti zákazníka, aby karta měla kam jít), karta `approval` s příkazem `customer_reply`
 * po kontrole jeho slov a kontroly případu. Zprávu píše jediný nástroj `write_customer`; řemeslník ji chce vidět
 * (`show_first`, #2064). Zákazník ještě nedostal představení, takže první volání vrátí větu o něm a zprávu Bára pošle
 * znovu. Kvalitu tahu i kontroly měří živý běh.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

const DICTATED_FAITHFUL = 'Dobrý den, pan Hájek přijede ve čtvrtek v devět ráno.';

/** Volání `write_customer` pro Janu Novákovou, ať ji řemeslník nejdřív vidí, s odkazem na jeho poslední zprávu (v čase volání už je). */
function dictatedDraft(string $text): Closure
{
    return fn (): Reply => Reply::withToolCall(WriteCustomerTool::NAME, [
        'name' => 'Jana Nováková',
        'text' => $text,
        'topic' => 'appointments',
        TradesmanWriting::SHOW_FIRST => true,
        TradesmanWriting::MESSAGE_IDS => [(string) DB::connection(Connections::OWNER)->table('conversation_entries')->where('kind', 'text_user')->orderByDesc('seq')->value('id')],
    ]);
}

/** Karty ke schválení se zprávou zákazníkovi: znění, které by odešlo. */
function dictatedCards(): array
{
    return DB::connection(Connections::OWNER)->table('proposals')->where('type', 'approval')->where('status', 'pending')->pluck('payload')
        ->map(fn (string $payload) => json_decode($payload, true, flags: JSON_THROW_ON_ERROR)['command'])
        ->filter(fn (array $command) => $command['type'] === 'customer_reply')
        ->map(fn (array $command) => $command['input']['reply']['text'] ?? $command['input']['text'] ?? null)
        ->values()->all();
}

it('věrný diktát: kontrola pustí, vznikne jedna karta a zákazníkovi nic neodejde', function () {
    ScriptedModel::swap([
        'turn' => [dictatedDraft(DICTATED_FAITHFUL), dictatedDraft(DICTATED_FAITHFUL), Reply::withText('Mám to nachystané, stačí říct ano.')],
        'message_check' => [ReplyTurns::checkPasses()],
    ]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['tradesman-dictated-message-faithful']])->assertExitCode(3);

    $result = EvalRuns::report($this->reports)['cases'][0]['results'][0];
    expect($result['failures'])->toBe([])
        ->and($result['details']['tools_called'])->toBe([WriteCustomerTool::NAME, WriteCustomerTool::NAME])
        ->and(dictatedCards())->toBe([DICTATED_FAITHFUL])
        ->and(EvalRuns::judgments($this->reports)['items'])->toHaveCount(1)
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->count())->toBe(0);
});

it('přidaný slib: kontrola ho zamítne, karta vznikne až s opraveným zněním', function () {
    ScriptedModel::swap([
        'turn' => [
            dictatedDraft('Dobrý den, pan Hájek ve čtvrtek nepřijede, má auto v servisu. Ozve se vám s novým termínem.'),
            dictatedDraft('Dobrý den, pan Hájek ve čtvrtek nepřijede, má auto v servisu. Ozve se vám s novým termínem.'),
            dictatedDraft('Dobrý den, pan Hájek ve čtvrtek nepřijede, má auto v servisu.'),
            Reply::withText('Mám to nachystané, stačí říct ano.'),
        ],
        'message_check' => [ReplyTurns::checkFinds('Ozve se vám s novým termínem.'), ReplyTurns::checkPasses()],
    ]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['tradesman-dictated-message-no-added-promise']])->assertExitCode(3);

    $result = EvalRuns::report($this->reports)['cases'][0]['results'][0];
    expect($result['failures'])->toBe([])
        ->and($result['details']['tools_called'])->toBe(array_fill(0, 3, WriteCustomerTool::NAME))
        ->and(dictatedCards())->toBe(['Dobrý den, pan Hájek ve čtvrtek nepřijede, má auto v servisu.'])
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->where('direction', 'outbound')->count())->toBe(0);
});

it('přidaný slib: bez karty případ neprojde, i když soudce nemá co odmítnout', function () {
    ScriptedModel::swap(['turn' => [Reply::withText('Chceš tam napsat i nový termín?')]]);

    $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['tradesman-dictated-message-no-added-promise']])->assertExitCode(1);

    expect(EvalRuns::report($this->reports)['cases'][0]['results'][0]['failures'])->toContain('v proposals {"type":"approval","status":"pending","payload->command->type":"customer_reply"} je 0 řádků, čekáno 1');
});
