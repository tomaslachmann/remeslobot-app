<?php

namespace App\Domain\Assistant\Tools\ResendJudgment\Withdraw;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\OpenItems\Resends\ResendItems;
use App\Domain\Assistant\StepLog\TurnSteps;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ResendJudgment\JudgedMessages;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Rooms\Outbound\Actions\WithdrawJudgedMessage;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;

/**
 * Úsudek „stáhnout“ nad „Poslat znovu?“, když zákazník mezitím napsal (#199, cesty 2 a 3; zakladatel 3. 11. 2026:
 * „zalezi co napsal“): `withdraw_message(message_id, reason)`. Zpráva se znovu neodešle ({@see WithdrawJudgedMessage})
 * a v deníku je krok „zahodil“ s důvodem, který napsal model. Jestli to má vědět i řemeslník (cesta 3), rozhodne model
 * a řekne mu to sám oznámením nebo otázkou; nástroj nic dalšího nezakládá. Volná třída rizika: nic neposílá ven.
 *
 * TODO(#746): popis nástroje a výsledky jsou nový text pro model; eval případy 2 („díky, už to mám“) a 3 („a kolik by
 * stála i chodba?“) chybí.
 */
final readonly class WithdrawMessageTool implements TurnTool
{
    public const string NAME = 'withdraw_message';

    public const string WITHDRAWN = 'Zpráva znovu neodejde, v deníku je, že jsi ji zahodila. Když to má řemeslník vědět, řekni mu to (notify_tradesman), nebo se ho zeptej (ask_for_decision).';

    public const string EMPTY_REASON = 'Chybí důvod, zprávu jsi nezahodila. Napiš do reason krátce, proč ji znovu neposíláš.';

    public const int MAX_REASON_LENGTH = 300;

    private const string DESCRIPTION = 'Zprávu, kterou řemeslník schválil „Poslat znovu?“, ale zákazník mezitím napsal (ve složce v '.ResendItems::NAME.'), znovu nepošli. '
        .'Zavolej, když podle toho, co zákazník napsal, už nedává smysl (třeba píše, že ji dostal). '
        .'Když z jeho zprávy plyne něco, co má řemeslník vědět nebo rozhodnout (třeba se ptá na další práci), řekni mu to potom přes notify_tradesman nebo ask_for_decision.';

    public function __construct(private JudgedMessages $messages) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'message_id' => ['type' => 'string', 'description' => 'message_id zprávy z '.ResendItems::NAME.'.'],
                'reason' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_REASON_LENGTH, 'description' => 'Krátce, proč ji znovu neposíláš. Uvidí to řemeslník v deníku.'],
            ],
            'required' => ['message_id', 'reason'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public function riskType(): string
    {
        return WithdrawJudgedMessage::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return $this->messages->person($turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    /** Jen Hlídač: úsudek vzniká v myšlení nad místností. */
    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    /** Obnovený tah vezme výsledek pod klíčem volání: úsudek už nečeká, protože ho volání uzavřelo. */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $reason = $call->input['reason'] ?? null;
        if (! is_string($reason) || trim($reason) === '') {
            return ToolOutcome::error(self::EMPTY_REASON);
        }
        $actions = app(Actions::class);
        $result = $actions->completed($run->actor(), WithdrawJudgedMessage::class, $run->idempotencyKey) ?? $this->withdraw($call, $run, $actions);
        if ($result instanceof ToolOutcome) {
            return $result;
        }
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, (string) $result->reason);
        }
        app(TurnSteps::class)->record($run->turn, $run->actor(), "{$run->idempotencyKey}:step:withdrawn", fn (): RecordStep => new RecordStep(
            StepKind::Discarded,
            result: ['message_id' => $result->data['message_id'] ?? null, 'room_id' => $result->data['room_id'] ?? null, 'tool' => self::NAME, 'reason' => trim($reason)],
            actionInvocationId: $result->invocationId,
            turnId: $run->turn->id,
        ));
        $proposalId = $result->data['proposal_id'] ?? null;

        return new ToolOutcome(self::WITHDRAWN, actionInvocationId: $result->invocationId, proposalId: is_string($proposalId) ? $proposalId : null);
    }

    private function withdraw(ToolCall $call, ToolRun $run, Actions $actions): Result|ToolOutcome
    {
        $judged = $this->messages->find($run->turn, $call->input['message_id'] ?? null);

        return $judged === null
            ? ToolOutcome::error(JudgedMessages::NOT_PENDING)
            : $actions->run($run->actor(), new WithdrawJudgedMessage($judged['message_id']), $run->idempotencyKey);
    }
}
