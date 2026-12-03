<?php

use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\RecordCost\RecordCostTool;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Předání po neúspěšném tahu řekne, co se v tahu provedlo (#1726). Řádky tabulky chování z ticketu v režimu řemeslník
 * nad skutečným režimem s fake modelem: tah skončí zálohou `unfinished_reply` (odpověď useknutá i po výtkách) a karta
 * předání nese věty o zápisech bez bloku (náklad) a odkazy na čekající karty.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    BlindFake::knows($this->scene->jobId, 'zakázka scény z přípravy testu; v rozhovoru ji Bára má z hledání (search_records), test ten krok vynechává');

    $this->cost = Reply::withToolCall(RecordCostTool::NAME, [
        'job_id' => $this->scene->jobId,
        'overhead' => false,
        'total' => 200000,
        'currency' => 'CZK',
        'description' => 'cesta k Novákovi',
        'purchased_on' => null,
    ], id: 'call_cost');

    /** Tah, který po `$replies` skončí useknutou odpovědí i po výtkách, a obsah předání (bez klíče `kind`). */
    $this->failedTurn = function (array $replies): array {
        $cut = new Reply([new Text('Zapsala jsem')], StopReason::MaxTokens);
        TradesmanTurns::ask($this->scene, 'Přidej náklad za cestu k Novákovi 2000 Kč.', [...$replies, ...array_fill(0, TurnLoop::MAX_RETURNED_ANSWERS + 2, $cut)]);
        $handoffs = Turns::handoffs($this->scene->company);
        expect($handoffs)->toHaveCount(1)
            ->and($handoffs[0]['payload']['reason'])->toBe('unfinished_reply');

        return $handoffs[0]['payload'];
    };
});

afterEach(fn () => Turns::repairInserts());

it('tah zapsal náklad a pak se odpověď nepovedla: karta předání řekne, že náklad je zapsaný', function () {
    $payload = ($this->failedTurn)([$this->cost]);

    expect($payload['done_writes'])->toBe(['Náklad je zapsaný: 2 000 Kč (cesta k Novákovi).'])
        ->and($payload)->not->toHaveKey('waiting_cards')
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('costs')->count()))->toBe(1);
});

it('tah nic nezapsal: karta předání je jako dnes, bez nových polí', function () {
    $payload = ($this->failedTurn)([]);

    expect($payload)->not->toHaveKey('done_writes')
        ->and($payload)->not->toHaveKey('waiting_cards')
        ->and(array_keys($payload))->toEqualCanonicalizing(['reason', 'after_input_id', 'last_input_id', 'pending_tools', 'customer_notified']);
});

it('tah založil kartu ke schválení: předání na ni odkáže a nezdvojí ji, věta o ní se nepíše', function () {
    $payload = ($this->failedTurn)([Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Dopoledne, nebo odpoledne?'], id: 'call_ask'), $this->cost]);
    $cards = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('type', 'question')->orderBy('created_at')->get()
        ->filter(fn (object $p) => json_decode($p->payload, true)['kind'] !== 'handoff')->pluck('id')->all());

    expect($cards)->toHaveCount(1)
        ->and($payload['waiting_cards'])->toBe($cards)
        ->and($payload['done_writes'])->toBe(['Náklad je zapsaný: 2 000 Kč (cesta k Novákovi).']);
});
