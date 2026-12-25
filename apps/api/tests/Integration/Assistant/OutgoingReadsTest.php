<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\ContextAnnotations;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Outcome\ToolHandover;
use App\Domain\Assistant\Outcome\ToolTemplate;
use App\Domain\Assistant\Outgoing\CustomerReply\CustomerReplyChannel;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanAnswerChannel;
use App\Domain\Assistant\Outgoing\WatcherMessage\WatcherMessageChannel;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\Calculate\CalculateTool;
use App\Domain\Assistant\Tools\CheckedText\CheckedText;
use App\Domain\Assistant\Tools\CheckedText\CheckedTextScope;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\DrawerTotals;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Drawer\SummedRecordKind;
use Tests\Support\Proposals;

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

/**
 * Jen vyhodnocení jednoho návrhu, bez přípravy tahu a zápisu odpovědi.
 *
 * @return array{assistant_turn_steps: int, model_calls: int}
 */
function outgoingSelects(Closure $judge): array
{
    $counts = ['assistant_turn_steps' => 0, 'model_calls' => 0];
    $active = true;
    DB::listen(static function (QueryExecuted $query) use (&$counts, &$active): void {
        if (! $active || ! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
            return;
        }
        foreach (array_keys($counts) as $table) {
            if (str_contains($query->sql, $table)) {
                $counts[$table]++;
            }
        }
    });
    try {
        $judge();
    } finally {
        $active = false;
    }

    return $counts;
}

it('načte kroky a volání jednou na hodnocenou odpověď řemeslníkovi', function (string $branch, bool $checked) {
    ['scene' => $scene] = DrawerTotals::scene();
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();
    $debts = Reply::withToolCall(ListRecordsTool::NAME, ['kind' => SummedRecordKind::NAME], id: 'call_list');
    if ($branch === 'memory') {
        TimeTravel::to($this, '2026-09-01 10:00');
        TradesmanTurns::ask($scene, 'Kdo mi dluží?', [$debts, Reply::withText('Adam a Bedřich.'), ReplyTurns::checkPasses()]);
        Turns::drainEvents();
        TimeTravel::to($this, '2026-09-01 10:04');
    }
    $tools = match ($branch) {
        'sum' => [Reply::withToolCall(CalculateTool::NAME, ['operation' => 'sum', 'amounts' => [3000, 4000]], id: 'call_calc')],
        'money' => [$debts],
        'memory' => [],
        'people', 'missing' => [Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'people'], id: 'call_people')],
    };
    $text = 'Podívala jsem se.';
    $reply = Reply::withText($text);
    TradesmanTurns::ask($scene, 'Co jsi zjistila?', [...$tools, $reply, ...($checked && $branch !== 'missing' ? [ReplyTurns::checkPasses()] : [])]);
    $input = TradesmanTurns::lastSaid($scene);
    $turn = CompanyContext::run($scene->company->id, fn () => TurnRecord::query()->where('mode', AssistantMode::Tradesman)->where('last_input_id', $input)->sole()->turn());
    $prompt = app(TurnRestore::class)->turn($turn)->prompt() ?? throw new LogicException('Chybí uložený rozhovor.');
    expect(ContextAnnotations::from($prompt)?->toolMemory !== [])->toBe($branch === 'memory');
    if ($branch === 'missing') {
        DB::connection(Connections::OWNER)->table('assistant_turn_steps')->where('turn_id', $turn->id)->where('kind', 'model_reply')->update(['model_call_id' => (string) Str::uuid7()]);
    }

    $model = FakeModel::swap($checked ? [ReplyTurns::checkPasses()] : []);
    $end = new TurnEnd($turn, new TurnInputs([], null), $reply, 0);
    $draft = new Draft($text, $text);
    $counts = outgoingSelects(function () use ($end, $draft) {
        $verdict = app(OutgoingText::class)->judge(app(TradesmanAnswerChannel::class), $end, fn () => $draft);
        expect($verdict->draft)->toBe($draft);
    });

    expect($model->prompts())->toHaveCount($checked ? 1 : 0)
        ->and($counts)->toBe(['assistant_turn_steps' => 1, 'model_calls' => 1]);
})->with([
    'součet' => ['sum', true],
    'neobnovitelný krok' => ['missing', true],
    'paměť nástrojů' => ['memory', true],
    'čtení částek' => ['money', true],
    'jen adresář, bez kontroly' => ['people', false],
]);

it('nečte uložené volání, když ho cesta nepotřebuje', function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    $text = 'Kde se oprava bude dělat?';
    FakeModel::swap([ReplyTurns::call($text), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    $turn = Turns::first($company);
    expect(app(TurnRestore::class)->turn($turn)->prompt())->not->toBeNull();

    $run = new ToolRun($turn, "turn:{$turn->id}:2:0", Actor::assistant($company->id));
    $model = FakeModel::swap([ReplyTurns::checkPasses(), ReplyTurns::checkPasses()]);
    $channel = app(CustomerReplyChannel::class);
    $judge = app(OutgoingText::class);
    $counts = outgoingSelects(function () use ($judge, $channel, $run, $room, $text) {
        expect($judge->judge($channel, $run, new Malformed('Oprav to.', 'Chybí text.'))->draft)->toBeNull()
            ->and($judge->judge($channel, $run, fn () => new Draft($text, $text, aboveGate: true))->draft)->toBeNull();

        $template = new ToolOutcome(ReplyCustomerTool::HANDED_OFF, endsTurn: true, handover: new ToolHandover(template: new ToolTemplate(HandoffTemplate::NAME)));
        expect($judge->judge($channel, $run, fn () => $template)->outcome())->toBe($template);

        $draft = new Draft($text, $text, basis: ['reply' => $text, 'facts' => []]);
        expect($judge->judge(app(WatcherMessageChannel::class), $run, fn () => $draft)->draft)->toBe($draft);

        $call = new ToolCall('call_next', ReplyCustomerTool::NAME, json_encode(['text' => $text, 'claims' => []], JSON_THROW_ON_ERROR));
        $verdict = $judge->judge($channel, $run, fn () => app(CheckedText::class)->of($call, $run, new CheckedTextScope($room, true)));
        expect($verdict->draft?->text)->toBe($text);
    });

    expect($counts['model_calls'])->toBe(0)
        ->and($model->prompts())->toHaveCount(2);
});
