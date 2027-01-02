<?php

namespace App\Domain\Proposals\Types\Approval;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\CarriesMessageText;
use App\Domain\Proposals\Commands\CommandSignature;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\FailureFactsCommand;
use App\Domain\Proposals\Commands\IssuesDocument;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\ProposesAgreements;
use App\Domain\Proposals\Commands\ReleasesBans;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\Approval\Agreements\AgreementChoice;
use App\Domain\Proposals\Types\Approval\BanRelease\BanReleaseChoice;
use App\Domain\Proposals\Types\Approval\SendTime\SendTimeChoice;
use App\Domain\Proposals\Types\ClosableInConversationType;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\CompletesPayload;
use App\Domain\Proposals\Types\CustomerLeftWaitingType;
use App\Domain\Proposals\Types\DecisionCardType;
use App\Domain\Proposals\Types\FailureFactsType;
use App\Domain\Proposals\Types\IssuesDocumentType;
use App\Domain\Proposals\Types\KindedType;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\RefusableType;
use App\Domain\Proposals\Types\RoomReturn;
use App\Domain\Proposals\Types\SendTimeOffer;
use App\Domain\Proposals\Types\Settlement;
use App\Domain\Proposals\Types\ShowsAgreements;
use App\Domain\Proposals\Types\SupersedableType;
use App\Domain\Proposals\Types\WordedFromData;

/**
 * Schválení: odložený příkaz, který čeká na souhlas (`{"text": …, "command": {"type": …,
 * "input": {…}}}`). Text je nepovinný: bez něj větu složí aplikace z typu a vstupu příkazu
 * (jen odkazy, žádná kopie jména; rozhodnutí zakladatele 3. 11. 2026 k „Poslat znovu?“).
 * Text ze vstupu: {@see ComposedText}. Odpověď je `{"decision": "approve" | "decline"}`; souhlas je závazný
 * a u návrhu s podpisem ho musí podepsat zařízení. Souhlas, po kterém odejde
 * zpráva zákazníkovi, nese i kdy (`send_at`, {@see SendTimeChoice}, #2550). Podpis vyžaduje příkaz sám, i podle
 * obsahu ({@see CommandSignature::required()}), volající ho může jen přidat. Bez odpovědi nikdy nevyprší do
 * „schváleno“, jen po 24 h nabídne zrušení. Rozhodnutí řemeslníka je jeho zpráva parťákovi (#761,
 * zakladatel 8. 11. 2026: „Ano, pokračovat“), Bára tak ví, jak to dopadlo, a sama pokračuje
 * ({@see ApprovalWords}). Odpovědět jde i větou v rozhovoru (#1809), souhlas s kartou s podpisem ale ne.
 * Schválení dohody, která se kříží s jinou, nabídne místo souhlasu volbu „Jednej sama“ / „Ptej se dál“ ({@see AgreementChoice},
 * #2470) a odpovídá se na ně jen na kartě. Nahradit jde jen kartu s odpovědí na zprávu zákazníka ({@see self::canSupersede()}).
 */
final readonly class ApprovalType implements CarriesMessageText, ClosableInConversationType, CompletesPayload, CustomerLeftWaitingType, DecisionCardType, FailureFactsType, IssuesDocumentType, KindedType, PayloadForModel, RefusableType, ShowsAgreements, SupersedableType, WordedFromData
{
    public const string NAME = 'approval';

    public const string APPROVE = 'approve';

    public const string DECLINE = 'decline';

    public function __construct(private DeferredCommands $commands, private AnsweredCustomerMessage $answered, private ApprovalWords $words, private AgreementChoice $agreements, private BanReleaseChoice $bans) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $payload, SubjectRef $subject): void
    {
        PayloadSchema::only($payload, self::shape(['type' => 'object']), 'invalid_payload');

        $text = array_key_exists('text', $payload) ? PayloadFields::text($payload, 'text', 'invalid_payload') : null;
        $call = ApprovalCall::of($payload);
        $command = $this->command($call);
        $command->validate($call->input, $subject);
        ComposedText::check($text, $command, $call->input);
    }

    public function complete(array $payload): array
    {
        try {
            return ComposedText::complete($payload, ApprovalCall::of($payload), $this->commands);
        } catch (Rejection) {
            return $payload; // obsah bez příkazu odmítne až validate
        }
    }

    /** Znění z dat má karta příkazu, který text skládá sám, s fakty, ze kterých ho složil ({@see ComposedText::factsOf()}). */
    public function factsFromData(Proposal $proposal): ?array
    {
        return ComposedText::factsOf($proposal->payload, $this->commands);
    }

    public function isWordedFromData(Proposal $proposal): bool
    {
        return ComposedText::composedFromData($proposal->payload, $this->commands);
    }

    /** Vstup příkazu pro model skládá příkaz, který tu schopnost má; ostatní a obsah, který dnešní tvar nepřečte, jdou, jak jsou uložené. */
    public function payloadForModel(array $payload): array
    {
        [$command, $call] = $this->stored($payload) ?? [null, null];

        return $command instanceof PayloadForModel && $call !== null
            ? [...$payload, 'command' => [...(array) $payload['command'], 'input' => $command->payloadForModel($call->input)]]
            : $payload;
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
        return PayloadSchema::object(['command' => ApprovalCall::shape($object)], ['text' => PayloadSchema::TEXT]);
    }

    public function closesInConversation(array $payload): bool
    {
        return false;
    }

    /** @throws Rejection */
    public function sentenceAnswers(Proposal $proposal): ?AnswerOptions
    {
        $options = $this->answerOptions($proposal);

        // O střetu dvou dohod rozhoduje jen řemeslník na kartě: „jo“ neříká, jestli má jednat, nebo se ptát. Otisk karty větou
        // říct nejde, místo něj platí uložený text ({@see AgreementChoice::answer()}).
        return $options->because !== null ? null
            : new AnswerOptions(array_map(fn (array $choice): array => array_diff_key($choice, [ProposesAgreements::BASIS => true]), $options->choices), sendTime: $options->sendTime);
    }

    public function signable(): bool
    {
        return true;
    }

    /** @throws Rejection */
    public function requiresSignature(array $payload): bool
    {
        $call = ApprovalCall::of($payload);

        return CommandSignature::required($this->command($call), $call->input);
    }

    public function followUp(): string
    {
        return 'offer_cancel';
    }

    /** Čas odeslání zprávy v odpovědi posoudí {@see SendTimeChoice}, souhlas s dohodami {@see AgreementChoice}. */
    public function answer(Proposal $proposal, array $answer): Answer
    {
        PayloadFields::only($answer, ['decision'], [SendTimeOffer::ANSWER, ProposesAgreements::PARTS, ProposesAgreements::CROSSINGS, ProposesAgreements::BASIS, ReleasesBans::RELEASES], 'invalid_answer');
        $decision = PayloadFields::oneOf($answer, 'decision', [self::APPROVE, self::DECLINE], 'invalid_answer');
        $stored = $this->stored($proposal->payload);
        $approved = $decision === self::APPROVE;
        $offer = $approved ? SendTimeChoice::of($proposal, $stored) : null;
        $sendAt = SendTimeChoice::answer($answer, $approved, $proposal, $offer);
        [$agreed, $changed] = $this->agreements->answer($answer, $approved, $proposal, $stored);
        $released = $this->bans->answer($answer, $approved, $proposal, $stored);

        return new Answer(['decision' => $decision, ...$sendAt, ...$agreed, ...$released], binding: $approved, incomplete: $changed ?? SendTimeChoice::missing($sendAt, $approved, $offer));
    }

    /**
     * Souhlas návrhu, který vyžaduje podpis, nabízí taky; bez podpisu ho odpověď odmítne. Když po souhlasu odejde
     * zpráva zákazníkovi, říká každý souhlas, kdy; pořadí je pořadí tlačítek ({@see SendTimeChoice::approvals()}).
     * Dohoda, která se kříží s jinou, prostý souhlas nemá: jen souhlas s volbou ({@see AgreementChoice}).
     * Zprávu proti dohodě pustí souhlas, který jmenuje i zákazy přibylé po vzniku karty ({@see BanReleaseChoice}).
     */
    public function answerOptions(Proposal $proposal): AnswerOptions
    {
        $stored = $this->stored($proposal->payload);
        $agreements = $this->agreements->options($stored);
        if ($agreements !== null) {
            return $agreements;
        }
        $offer = SendTimeChoice::of($proposal, $stored);
        $bans = $this->bans->of($proposal, $stored);
        $approve = ['decision' => self::APPROVE, ...$this->bans->fields($bans)];

        return new AnswerOptions([...SendTimeChoice::approvals($approve, $offer), ['decision' => self::DECLINE]], sendTime: $offer, because: $this->bans->because($bans));
    }

    public function agreements(Proposal $proposal, ?array $chosen = null, array $decisions = []): ?array
    {
        return $this->agreements->view($this->stored($proposal->payload), $chosen, $decisions);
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
        return $this->answered->inputOf($this->stored($proposal->payload));
    }

    /**
     * Novější karta s odpovědí na zprávu zákazníka nahradí starší čekající (#1990, zakladatel 13. 12. 2026: „Novější
     * nahradí starou“). Karta odpovědi je tatáž jako u {@see self::customerInputId()}; ostatní karty ne.
     */
    public function canSupersede(array $payload): bool
    {
        return $this->answered->inputOf($this->stored($payload)) !== null;
    }

    /** @throws Rejection */
    public function settle(Proposal $proposal): Settlement
    {
        return ($proposal->answer['decision'] ?? null) === self::APPROVE
            ? new Settlement(SettlementOutcome::Approved, ApprovalCall::of($proposal->payload))
            : new Settlement(SettlementOutcome::Declined);
    }

    public function refusedCall(Proposal $proposal): ?CommandCall
    {
        return $this->stored($proposal->payload)[1] ?? null;
    }

    /** Karta s odpovědí na zprávu zákazníka, která neodešla ({@see AnsweredCustomerMessage::leavesWaiting()}). */
    public function leavesCustomerWaiting(Proposal $proposal): bool
    {
        return $this->answered->leavesWaiting($proposal, $this->customerInputId($proposal));
    }

    /**
     * Příkaz uloženého obsahu návrhu a jeho volání ({@see ApprovalCall::stored()}).
     *
     * @param  array<string, mixed>  $payload
     * @return array{DeferredCommand, CommandCall}|null
     */
    private function stored(array $payload): ?array
    {
        return ApprovalCall::stored($payload, $this->commands);
    }

    /** @throws Rejection */
    private function command(CommandCall $call): DeferredCommand
    {
        return $this->commands->find($call->name)
            ?? throw new Rejection('invalid_payload', "Odložený příkaz {$call->name} neexistuje.");
    }

    /** Druh schválení je jméno odloženého příkazu (#228). */
    public function kind(Proposal $proposal): ?string
    {
        return $this->stored($proposal->payload)[1]->name ?? null;
    }

    public function kindLabel(Proposal $proposal): ?string
    {
        $command = $this->stored($proposal->payload)[0] ?? null;

        return $command instanceof LabelsKind ? $command->kindLabel() : null;
    }

    /** Doklad, který schválený příkaz vystavil (#1508): jen u provedeného schválení ({@see SettlementOutcome::Approved}), neprovedené nic nevystavilo. */
    public function issuedDocument(Proposal $proposal): ?string
    {
        [$command, $call] = $this->stored($proposal->payload) ?? [null, null];

        return $proposal->outcome === SettlementOutcome::Approved && $command instanceof IssuesDocument && $call !== null ? $command->issuedDocument($call->input) : null;
    }

    public function spokenQuestion(Proposal $proposal): ?string
    {
        return $this->words->spokenQuestion($proposal);
    }

    /** Znění zprávy zákazníkovi z příkazu karty ({@see ApprovalWords::messageText()}). */
    public function messageText(array $input): ?string
    {
        return $this->words->messageText($this->stored($input));
    }

    public function spokenAnswer(Proposal $proposal): ?string
    {
        $stored = $this->stored($proposal->payload);

        return $this->words->spokenAnswer($proposal, SendTimeChoice::waitingUntil($proposal, $stored), $stored[0] ?? null);
    }

    /** Obsah, který dnešní tvar nepřečte, dostane obecná slova ({@see ApprovalWords}). */
    public function colleagueNotice(Proposal $proposal, string $colleague): ?string
    {
        return $this->words->colleagueNotice($proposal, $colleague, $this->stored($proposal->payload)[1] ?? null);
    }

    public function failureFacts(array $proposals): array
    {
        $groups = [];
        foreach ($proposals as $id => $proposal) {
            $call = $this->stored($proposal->payload)[1] ?? null;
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
