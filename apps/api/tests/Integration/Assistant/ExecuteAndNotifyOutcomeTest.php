<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Templates\AppointmentTime;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\ExecuteAndNotify\ExecuteAndNotifyDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\Outcome\ToolCards;
use App\Domain\Assistant\Tools\Outcome\ToolHandover;
use App\Domain\Assistant\Tools\Outcome\ToolNotice;
use App\Domain\Assistant\Tools\Outcome\ToolTemplate;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;

/*
 * Proveď a oznam vrací kopii výsledku s oznámením řemeslníkovi jako návrhem: nic dalšího se cestou
 * neztratí, ani šablona zákazníkovi s tvrzeními, klíčem (#227) a odkazem (#1962), ani věta do rozhovoru (#1171),
 * ani záznamy, které výsledek hlídá pro paměť nástrojů (`watched`, #1717).
 */

uses(CleanDatabase::class);

const NOTIFIED_TOOL = 'notified_tool';

it('proveď a oznam předá výsledek nástroje celý, změní jen návrh (oznámení řemeslníkovi)', function () {
    $scene = Appointments::scene();
    $outcome = (new ToolOutcome(
        'Hotovo.',
        actionInvocationId: 'invocation',
        endsTurn: true,
        notice: new ToolNotice('Provedeno bez ptaní.'),
        handover: new ToolHandover(
            block: new Block('day', ['date' => '2026-11-09']),
            conversationNote: 'Věta do rozhovoru.',
            reply: new CheckedReply('Odpověď.'),
            template: new ToolTemplate('šablona', [AppointmentTime::in(Timezone::fromStored('Europe/Prague'), CarbonImmutable::parse('2026-11-10 09:00'))], 'klíč', new MessageLinkRef('portal', 'odkaz')),
        ),
        cards: new ToolCards(pendingQuestion: 'otázka'),
        reachedTradesman: 'reached',
    ))->touching(RecordAddress::parse('jobs/'.Str::uuid7()))
        ->watching(['address' => 'agreements/'.Str::uuid7()])
        ->inputOnly();
    app()->instance('test.notified_tool', new class($outcome) implements Free, TurnTool
    {
        public function __construct(private ToolOutcome $outcome) {}

        public function name(): string
        {
            return NOTIFIED_TOOL;
        }

        public function definition(): Tool
        {
            return new Tool(NOTIFIED_TOOL, 'Něco provede.', '{"type":"object","properties":{}}');
        }

        public function riskType(): string
        {
            return self::class;
        }

        public function defer(ToolCall $call, ToolRun $run): ?Deferral
        {
            return null;
        }

        public function person(ToolCall $call, AssistantTurn $turn): ?string
        {
            return null;
        }

        public function modes(): array
        {
            return [AssistantMode::Tradesman];
        }

        public function run(ToolCall $call, ToolRun $run): ToolOutcome
        {
            return $this->outcome;
        }
    });
    app()->tag(['test.notified_tool'], AssistantServiceProvider::TOOLS);
    app()->forgetInstance(TurnTools::class);
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($scene->company->id, $scene->workerId));

    $queries = 0;
    \Illuminate\Support\Facades\DB::listen(static function () use (&$queries): void {
        $queries++;
    });
    $notified = app(ExecuteAndNotifyDecision::class)->apply(new ToolCall('call_1', NOTIFIED_TOOL, '{}'), $run, new GateVerdict(ExecuteAndNotifyDecision::NAME));
    fwrite(STDERR, "\nSQL execute_and_notify {$queries}\n");

    expect($notified->proposalId)->not->toBeNull()
        ->and($notified->notice)->toBeNull()
        ->and($outcome->proposalId)->toBeNull()
        ->and($outcome->notice?->text)->toBe('Provedeno bez ptaní.')
        ->and(array_diff_key(get_object_vars($notified), ['proposalId' => true, 'notice' => true]))
        ->toEqual(array_diff_key(get_object_vars($outcome), ['proposalId' => true, 'notice' => true]));
});
