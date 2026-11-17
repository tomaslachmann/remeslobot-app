<?php

namespace App\Domain\Proposals\Types\Approval;

use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\AnswersCustomerMessage;
use App\Domain\Proposals\Commands\DecisionWords;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\DescribesDecision;
use App\Domain\Proposals\Commands\FailureFactsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\CompletesPayload;
use App\Domain\Proposals\Types\CustomerLeftWaitingType;
use App\Domain\Proposals\Types\FailureFactsType;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\RoomReturn;
use App\Domain\Proposals\Types\Settlement;
use App\Domain\Proposals\WithdrawnBy;
use App\Domain\Steps\Steps;

/**
 * Schválení: odložený příkaz, který čeká na souhlas (`{"text": …, "command": {"type": …, "input": {…}}}`). Text je nepovinný:
 * bez něj větu složí aplikace z typu a vstupu příkazu (jen odkazy, žádná kopie jména; rozhodnutí zakladatele 3. 11. 2026
 * k „Poslat znovu?“). Text ze vstupu: {@see ComposedText}. Odpověď je `{"decision": "approve" | "decline"}`; souhlas je závazný
 * a u návrhu s podpisem ho musí podepsat zařízení. Podpis vyžaduje příkaz sám ({@see DeferredCommand::requiresSignature()}),
 * volající ho může jen přidat. Bez odpovědi nikdy nevyprší do „schváleno“, jen po 24 h nabídne zrušení. Rozhodnutí řemeslníka
 * je jeho zpráva parťákovi (#761, zakladatel 8. 11. 2026: „Ano, pokračovat“), Bára tak ví, jak to dopadlo, a sama pokračuje.
 */
final readonly class ApprovalType implements CompletesPayload, CustomerLeftWaitingType, FailureFactsType
{
    public const string NAME = 'approval';

    private const string APPROVE = 'approve';

    private const string DECLINE = 'decline';

    public function __construct(private DeferredCommands $commands, private Steps $steps, private WithdrawnBy $withdrawnBy) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $payload, SubjectRef $subject): void
    {
        PayloadSchema::only($payload, self::shape(['type' => 'object']), 'invalid_payload');

        $text = array_key_exists('text', $payload) ? PayloadFields::text($payload, 'text', 'invalid_payload') : null;
        $call = $this->call($payload);
        $command = $this->command($call);
        $command->validate($call->input, $subject);
        ComposedText::check($text, $command, $call->input);
    }

    public function complete(array $payload): array
    {
        try {
            return ComposedText::complete($payload, $this->call($payload), $this->commands);
        } catch (Rejection) {
            return $payload; // obsah bez příkazu odmítne až validate
        }
    }

    public function payloadSchema(string $object): string
    {
        return PayloadSchema::json(self::shape(json_decode($object, true, flags: JSON_THROW_ON_ERROR)));
    }

    /**
     * Tvar obsahu: schéma pro kontrakt i seznam polí pro validaci.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function shape(mixed $object): array
    {
        return PayloadSchema::object(['command' => self::commandShape($object)], ['text' => PayloadSchema::TEXT]);
    }

    /**
     * Odložený příkaz v obsahu; vstup je objekt, Eloquent ale čte prázdný vstup jako pole a API ho
     * serializuje jako [].
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function commandShape(mixed $object): array
    {
        return PayloadSchema::object([
            'type' => PayloadSchema::TEXT,
            'input' => ['anyOf' => [$object, ['type' => 'array', 'const' => []]]],
        ]);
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

    /**
     * Na zprávu zákazníka odkazuje příkaz (#801), obsah návrhu se kvůli tomu nemění. Je to jen
     * podklad pro kartu: obsah, který dnešní tvar nepřečte, ji nesmí shodit i s celým výpisem.
     *
     * @throws void
     */
    public function customerInputId(Proposal $proposal): ?string
    {
        try {
            $call = $this->call($proposal->payload);
        } catch (Rejection) {
            return null;
        }
        $command = $this->commands->find($call->name);

        return $command instanceof AnswersCustomerMessage ? $command->customerInputId($call->input) : null;
    }

    /** @throws Rejection */
    public function settle(Proposal $proposal): Settlement
    {
        return ($proposal->answer['decision'] ?? null) === self::APPROVE
            ? new Settlement(SettlementOutcome::Approved, $this->call($proposal->payload))
            : new Settlement(SettlementOutcome::Declined);
    }

    /**
     * Karta s odpovědí na zprávu zákazníka (#801), která neodešla: řemeslník ji zamítl nebo stáhl, nebo
     * schválená neprošla (#1072, zakladatel 14. 11. 2026: „Ano, kromě stažení Bárou (Recommended)“). Kartu,
     * kterou stáhla Bára (vrácení přiřazení, zastavený tah), zákazník nečeká: dostal šablonu předání. Obsah,
     * který dnešní tvar nepřečte, šablonu nepošle.
     */
    public function leavesCustomerWaiting(Proposal $proposal): bool
    {
        $unsent = match ($proposal->outcome) {
            SettlementOutcome::Declined, SettlementOutcome::Failed => true,
            SettlementOutcome::Withdrawn => $this->withdrawnBy->person($proposal->id) !== null,
            SettlementOutcome::Approved, SettlementOutcome::Answered, null => false,
        };

        return $unsent && $this->customerInputId($proposal) !== null;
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
        PayloadSchema::only($command, self::commandShape(['type' => 'object']), 'invalid_payload');

        return new CommandCall(PayloadFields::text($command, 'type', 'invalid_payload'), PayloadFields::object($command, 'input', 'invalid_payload'));
    }

    /** Text karty, jak ho řemeslník viděl; karta bez textu znění nemá. */
    public function spokenQuestion(Proposal $proposal): ?string
    {
        $text = $proposal->payload['text'] ?? null;

        return is_string($text) ? $text : null;
    }

    /**
     * Jak rozhodnutí dopadlo, jako by to napsal, bez mužského rodu: může to psát i řemeslnice. Ťuknutí
     * na zrušení je jeho rozhodnutí. Karta, o které nerozhodl (Bára si ji vzala zpět, #762, nebo se
     * zavřela sama), jeho zprávou není a tah nespustí.
     */
    public function spokenAnswer(Proposal $proposal): ?string
    {
        return match ($proposal->outcome) {
            SettlementOutcome::Approved => 'Schváleno, je to hotové.',
            SettlementOutcome::Failed => $this->notDone($proposal),
            SettlementOutcome::Declined => 'Nechci to.',
            SettlementOutcome::Withdrawn => $this->withdrawnBy->person($proposal->id) === null ? null : 'Zrušeno, už to nechci.',
            default => null,
        };
    }

    /** Čeho se karta týká, říká příkaz; volný text karty ani chyby do věty nepatří. */
    public function colleagueNotice(Proposal $proposal, string $colleague): ?string
    {
        $words = $this->decisionWords($proposal);

        return match ($proposal->outcome) {
            SettlementOutcome::Approved => "{$words->thing} má {$colleague} {$words->approved}.",
            SettlementOutcome::Failed => "{$words->thing} má {$colleague} {$words->approved}, ale {$words->failed}.",
            SettlementOutcome::Declined => "{$words->thing} má {$colleague} {$words->declined}.",
            SettlementOutcome::Withdrawn => "{$words->thing} má {$colleague} {$words->withdrawn}.",
            SettlementOutcome::Answered, null => null,
        };
    }

    /** Obsah, který dnešní tvar nepřečte, větu o selhání vzít nesmí: řekne se obecně. */
    private function decisionWords(Proposal $proposal): DecisionWords
    {
        try {
            $call = $this->call($proposal->payload);
        } catch (Rejection) {
            return DecisionWords::general();
        }
        $command = $this->commands->find($call->name);

        return $command instanceof DescribesDecision
            ? $command->decisionWords(new SubjectRef($proposal->subject_type, $proposal->subject_id))
            : DecisionWords::general();
    }

    /**
     * Důvod skládá modul příkazu jako fakt. Záznam se váže k řemeslníkovu rozhodnutí a důvod
     * popisuje jeho výsledek. Konflikt verze má jen technickou zprávu s názvem třídy a ID, a
     * ta do rozhovoru nepatří.
     *
     * TODO(#780): důvody ostatních příkazů (`ExtendAppointmentHold`: „Uvolni ho…“) mluví k Báře; karta
     * s nimi do rozhovoru přijde až se zápisovým nástrojem nad termínem.
     */
    private function notDone(Proposal $proposal): string
    {
        $result = $this->steps->discardedResult($proposal->id);
        $reason = ($result['outcome'] ?? null) === Outcome::Conflict->value ? 'mezitím se to změnilo.' : ($result['reason'] ?? null);

        return is_string($reason) ? "Schváleno, ale nešlo to: {$reason}" : 'Schváleno, ale nešlo to.';
    }

    public function failureFacts(array $proposals): array
    {
        $groups = [];
        foreach ($proposals as $id => $proposal) {
            try {
                $call = $this->call($proposal->payload);
            } catch (Rejection) {
                continue;
            }
            $groups[$call->name][$id] = [
                'subject' => new SubjectRef($proposal->subject_type, $proposal->subject_id),
                'input' => $call->input,
            ];
        }

        $facts = [];
        foreach ($groups as $name => $calls) {
            $command = $this->commands->find($name);
            if ($command instanceof FailureFactsCommand) {
                $facts += $command->failureFacts($calls);
            }
        }

        return $facts;
    }

    /** Schválení z vrácených zpráv už nemá nad čím stát. */
    public function onRoomReturn(Proposal $proposal): RoomReturn
    {
        return RoomReturn::close();
    }
}
