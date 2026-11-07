<?php

namespace App\Domain\Proposals\Types\Approval;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\Settlement;

/**
 * Schválení: odložený příkaz, který čeká na souhlas (`{"text": …, "command": {"type": …,
 * "input": {…}}}`). Text je nepovinný: bez něj větu složí aplikace z typu a vstupu příkazu
 * (jen odkazy, žádná kopie jména; rozhodnutí zakladatele 3. 11. 2026 k „Poslat znovu?“). Odpověď je `{"decision": "approve" | "decline"}`; souhlas je závazný
 * a u návrhu s podpisem ho musí podepsat zařízení. Podpis vyžaduje příkaz sám
 * ({@see DeferredCommand::requiresSignature()}), volající ho může jen přidat. Bez odpovědi nikdy nevyprší do
 * „schváleno“, jen po 24 h nabídne zrušení.
 */
final readonly class ApprovalType implements ProposalType
{
    public const string NAME = 'approval';

    private const string APPROVE = 'approve';

    private const string DECLINE = 'decline';

    public function __construct(private DeferredCommands $commands) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $payload, SubjectRef $subject): void
    {
        PayloadFields::only($payload, ['command'], ['text'], 'invalid_payload');

        if (array_key_exists('text', $payload)) {
            PayloadFields::text($payload, 'text', 'invalid_payload');
        }
        $call = $this->call($payload);
        $this->command($call)->validate($call->input, $subject);
    }

    /** Vstup příkazu je objekt; Eloquent čte prázdný vstup jako pole, API ho serializuje jako []. */
    public function payloadSchema(string $object): string
    {
        $command = PayloadSchema::object([
            'type' => PayloadSchema::TEXT,
            'input' => ['anyOf' => [json_decode($object, true, flags: JSON_THROW_ON_ERROR), ['type' => 'array', 'const' => []]]],
        ]);

        return PayloadSchema::json(PayloadSchema::object(['command' => $command], ['text' => PayloadSchema::TEXT]));
    }

    public function signable(): bool
    {
        return true;
    }

    /** @throws Rejection */
    public function requiresSignature(array $payload): bool
    {
        return $this->command($this->call($payload))->requiresSignature();
    }

    public function followUp(): string
    {
        return 'offer_cancel';
    }

    public function answer(Proposal $proposal, array $answer): Answer
    {
        PayloadFields::only($answer, ['decision'], [], 'invalid_answer');
        $decision = PayloadFields::oneOf($answer, 'decision', [self::APPROVE, self::DECLINE], 'invalid_answer');

        return new Answer(['decision' => $decision], binding: $decision === self::APPROVE);
    }

    /** Souhlas návrhu, který vyžaduje podpis, nabízí taky; bez podpisu ho odpověď odmítne. */
    public function answerOptions(Proposal $proposal): AnswerOptions
    {
        return new AnswerOptions([['decision' => self::APPROVE], ['decision' => self::DECLINE]]);
    }

    public function appointmentIds(Proposal $proposal): array
    {
        return [];
    }

    public function customerInputId(Proposal $proposal): null
    {
        return null;
    }

    /** @throws Rejection */
    public function settle(Proposal $proposal): Settlement
    {
        return ($proposal->answer['decision'] ?? null) === self::APPROVE
            ? new Settlement(SettlementOutcome::Approved, $this->call($proposal->payload))
            : new Settlement(SettlementOutcome::Declined);
    }

    /** @throws Rejection */
    private function command(CommandCall $call): DeferredCommand
    {
        return $this->commands->find($call->name)
            ?? throw new Rejection('invalid_payload', "Odložený příkaz {$call->name} neexistuje.");
    }

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection
     */
    private function call(array $payload): CommandCall
    {
        $command = PayloadFields::object($payload, 'command', 'invalid_payload');
        PayloadFields::only($command, ['type', 'input'], [], 'invalid_payload');

        return new CommandCall(PayloadFields::text($command, 'type', 'invalid_payload'), PayloadFields::object($command, 'input', 'invalid_payload'));
    }
}
