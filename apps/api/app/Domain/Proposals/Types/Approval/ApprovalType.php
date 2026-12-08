<?php

namespace App\Domain\Proposals\Types\Approval;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\AnswersCustomerMessage;
use App\Domain\Proposals\Commands\CommandSignature;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\FailureFactsCommand;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\OffersMorning;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\Approval\Morning\MorningChoice;
use App\Domain\Proposals\Types\ClosableInConversationType;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\CompletesPayload;
use App\Domain\Proposals\Types\CustomerLeftWaitingType;
use App\Domain\Proposals\Types\DecisionCardType;
use App\Domain\Proposals\Types\FailureFactsType;
use App\Domain\Proposals\Types\KindedType;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\RoomReturn;
use App\Domain\Proposals\Types\Settlement;
use App\Domain\Proposals\WithdrawnBy;

/**
 * Schválení: odložený příkaz, který čeká na souhlas (`{"text": …, "command": {"type": …,
 * "input": {…}}}`). Text je nepovinný: bez něj větu složí aplikace z typu a vstupu příkazu
 * (jen odkazy, žádná kopie jména; rozhodnutí zakladatele 3. 11. 2026 k „Poslat znovu?“).
 * Text ze vstupu: {@see ComposedText}. Odpověď je `{"decision": "approve" | "decline"}`; souhlas je závazný
 * a u návrhu s podpisem ho musí podepsat zařízení. Příkaz se zprávou zákazníkovi přijme se souhlasem
 * i volbu „Ráno v …“ (`"morning": true`, #465) a v noci ji nabídne jako další možnost ({@see MorningChoice}). Podpis vyžaduje příkaz sám, i podle
 * obsahu ({@see CommandSignature::required()}), volající ho může jen přidat. Bez odpovědi nikdy nevyprší do
 * „schváleno“, jen po 24 h nabídne zrušení. Rozhodnutí řemeslníka je jeho zpráva parťákovi (#761,
 * zakladatel 8. 11. 2026: „Ano, pokračovat“), Bára tak ví, jak to dopadlo, a sama pokračuje
 * ({@see ApprovalWords}). Odpovědět jde i větou v rozhovoru (#1809), souhlas s kartou s podpisem ale ne.
 */
final readonly class ApprovalType implements ClosableInConversationType, CompletesPayload, CustomerLeftWaitingType, DecisionCardType, FailureFactsType, KindedType
{
    public const string NAME = 'approval';

    private const string APPROVE = 'approve';

    private const string DECLINE = 'decline';

    public function __construct(private DeferredCommands $commands, private WithdrawnBy $withdrawnBy, private ApprovalWords $words) {}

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

    public function closesInConversation(array $payload): bool
    {
        return false;
    }

    public function answeredBySentence(array $payload): bool
    {
        return true;
    }

    public function signable(): bool
    {
        return true;
    }

    /** @throws Rejection */
    public function requiresSignature(array $payload): bool
    {
        $call = $this->call($payload);

        return CommandSignature::required($this->command($call), $call->input);
    }

    public function followUp(): string
    {
        return 'offer_cancel';
    }

    /** Volbu „Ráno v …“ v odpovědi posoudí {@see MorningChoice}. */
    public function answer(Proposal $proposal, array $answer): Answer
    {
        PayloadFields::only($answer, ['decision'], [OffersMorning::ANSWER], 'invalid_answer');
        $decision = PayloadFields::oneOf($answer, 'decision', [self::APPROVE, self::DECLINE], 'invalid_answer');
        $morning = MorningChoice::answer($answer, $decision === self::APPROVE, $proposal, $this->stored($proposal));

        return new Answer(['decision' => $decision, ...$morning], binding: $decision === self::APPROVE);
    }

    /**
     * Souhlas návrhu, který vyžaduje podpis, nabízí taky; bez podpisu ho odpověď odmítne. V noci u příkazu se
     * zprávou zákazníkovi i souhlas s volbou „Ráno v …“ a okamžik, kdy by zpráva odešla ({@see OffersMorning::morning()}).
     */
    public function answerOptions(Proposal $proposal): AnswerOptions
    {
        $morning = MorningChoice::at($proposal, $this->stored($proposal));
        $later = $morning === null ? [] : [['decision' => self::APPROVE, OffersMorning::ANSWER => true]];

        return new AnswerOptions([['decision' => self::APPROVE], ...$later, ['decision' => self::DECLINE]], morningAt: $morning);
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
        $stored = $this->stored($proposal);

        return $stored !== null && $stored[0] instanceof AnswersCustomerMessage ? $stored[0]->customerInputId($stored[1]->input) : null;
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

    /**
     * Příkaz uloženého návrhu a jeho volání; `null`, když obsah dnešní tvar nepřečte nebo příkaz už neexistuje.
     * Karta ani výpis kvůli tomu nespadnou.
     *
     * @return array{DeferredCommand, CommandCall}|null
     */
    private function stored(Proposal $proposal): ?array
    {
        try {
            $call = $this->call($proposal->payload);
        } catch (Rejection) {
            return null;
        }
        $command = $this->commands->find($call->name);

        return $command === null ? null : [$command, $call];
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

    /** Druh schválení je jméno odloženého příkazu (#228). */
    public function kind(Proposal $proposal): ?string
    {
        return $this->stored($proposal)[1]->name ?? null;
    }

    public function kindLabel(Proposal $proposal): ?string
    {
        $command = $this->stored($proposal)[0] ?? null;

        return $command instanceof LabelsKind ? $command->kindLabel() : null;
    }

    public function spokenQuestion(Proposal $proposal): ?string
    {
        return $this->words->spokenQuestion($proposal);
    }

    public function spokenAnswer(Proposal $proposal): ?string
    {
        $stored = $this->stored($proposal);

        return $this->words->spokenAnswer($proposal, MorningChoice::waitingUntil($proposal, $stored), $stored[0] ?? null);
    }

    /** Obsah, který dnešní tvar nepřečte, dostane obecná slova ({@see ApprovalWords}). */
    public function colleagueNotice(Proposal $proposal, string $colleague): ?string
    {
        return $this->words->colleagueNotice($proposal, $colleague, $this->stored($proposal)[1] ?? null);
    }

    public function failureFacts(array $proposals): array
    {
        $groups = [];
        foreach ($proposals as $id => $proposal) {
            $call = $this->stored($proposal)[1] ?? null;
            if ($call === null) {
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
