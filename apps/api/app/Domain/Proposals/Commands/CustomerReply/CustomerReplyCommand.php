<?php

namespace App\Domain\Proposals\Commands\CustomerReply;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\AnswersCustomerMessage;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use LogicException;

/**
 * Odpověď zákazníkovi ke schválení (návrh §1.4, §2.4): po souhlasu ji exekutor předá odchozí
 * zprávě do místnosti, které návrh patří, s původem `initiated_by` určeným při vzniku návrhu
 * (Hlídač `assistant`, rozhovor se zákazníkem `reply`, diktát řemeslníka `tradesman`). Původ
 * je v obsahu návrhu, takže ho kryje otisk i podpis a po vzniku se změnit nedá. Odesílá
 * parťák (`Actor::assistant`), schvalující řemeslník je v datech zprávy.
 *
 * Původ z obsahu je jen tvrzení parťáka. Platí, jen když ho dovolí tah, který návrh založil
 * ({@see TurnOrigins}), a `reply` navíc jen s `reply_to_input_id`; jinak se zpráva bere jako
 * `assistant` (zeď 22–06, tiché hodiny, strop). Rozhodnutí zakladatele 3. 11. 2026 (review
 * #186): „Kód podle vzniku“.
 *
 * Nepovinný `channel` je kanál, o který si zákazník řekl („napište mi SMS“); pozná to model,
 * návrh ho jen nese (šev pro #104, moje rozhodnutí (implementace)).
 *
 * Zprávu předá stejnou hranicí jako tah ({@see CustomerOutbox}): kanál, persona a oznámení AI
 * platí i pro schválenou odpověď. Vstup místnosti, na který odpověď odpovídá
 * (`reply_to_input_id`, z tahu, který návrh založil), určí kanál; `null` (Hlídač, diktát bez
 * vstupu zákazníka) = kanál poslední příchozí zprávy. Zmizí-li vstup do provedení (výmaz člověka,
 * #73), hranice vrátí odmítnutí `input_gone` (bez příchozí zprávy `no_reply_channel`) a návrh
 * skončí `failed`. Odchozí zprávy (#36) v transakci exekutora zprávu jen zařadí, odešle ji
 * dispečer po commitu (kontrakt {@see DeferredCommand::execute()}).
 *
 * Odpověď s tvrzeními (karta z `reply_customer`, #630) nese text, který řemeslník viděl, text modelu
 * se zástupnými místy a tvrzení. Před odesláním je port ({@see ApprovedClaims}) ověří znovu proti
 * aktuálnímu scénáři: když položka mezitím přestala platit nebo by text vyšel jinak, zpráva
 * neodejde, příkaz vrátí odmítnutí `claims_changed` s důvodem, návrh skončí „neprovedeno“ a
 * řemeslníkovi přijde zpráva, protože karta mu po schválení zmizí. Port se bere z kontejneru až tady: ověření sahá na scoped služby a příkaz
 * drží registr, který žije celý běh workeru (`TurnToolsGraphTest`).
 */
final readonly class CustomerReplyCommand implements AnswersCustomerMessage
{
    public const string NAME = 'customer_reply';

    /** Kód odmítnutí odpovědi, jejíž tvrzení mezi kartou a schválením přestala platit (#630). */
    public const string CLAIMS_CHANGED = 'claims_changed';

    public function __construct(private CustomerOutbox $outbox, private TurnOrigins $origins, private Channels $channels) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Příkaz pro odpověď na kartě: jediné místo, kde se skládá jeho vstup.
     *
     * @param  array<string, mixed>  $reply  odpověď v tvaru `reply_customer`
     */
    public static function call(InitiatedBy $initiatedBy, array $reply, ?string $replyToInputId): CommandCall
    {
        return new CommandCall(self::NAME, ['initiated_by' => $initiatedBy->value, 'reply' => $reply, 'reply_to_input_id' => $replyToInputId]);
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['initiated_by', 'reply', 'reply_to_input_id'], ['channel'], 'invalid_payload');
        if (array_key_exists('channel', $input)) {
            PayloadFields::oneOf($input, 'channel', $this->channels->names(), 'invalid_payload');
        }
        PayloadFields::id($input, 'reply_to_input_id', 'invalid_payload', nullable: true);
        PayloadFields::oneOf($input, 'initiated_by', array_column(InitiatedBy::cases(), 'value'), 'invalid_payload');
        PayloadFields::object($input, 'reply', 'invalid_payload');

        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Odpověď zákazníkovi patří do místnosti.');
        }
        $replyTo = $input['reply_to_input_id'];

        if (is_string($replyTo) && ! $this->outbox->canReplyTo($subject->id, $replyTo)) {
            throw new Rejection('invalid_payload', 'Vstup, na který odpověď odpovídá, není příchozí zpráva místnosti.');
        }
        if ($replyTo === null && self::hasClaims($input['reply'])) {
            throw new Rejection('invalid_payload', 'Odpověď s tvrzeními odpovídá na zprávu zákazníka.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    /** Vstup, na který odpověď odpovídá, je v obsahu návrhu od jeho vzniku, takže ho mají i starší návrhy a kryje ho otisk. */
    public function customerInputId(array $input): ?string
    {
        /** @var string|null validate() hlídá UUID */
        return $input['reply_to_input_id'] ?? null;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::assistant($command->companyId);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{initiated_by: string, reply: array<string, mixed>, reply_to_input_id: string|null, channel?: string} $input */
        $input = $command->input;
        $refusal = self::hasClaims($input['reply']) ? app(ApprovedClaims::class)->refusal($command->companyId, $command->subject->id, (string) $input['reply_to_input_id'], $input['reply']) : null;

        if ($refusal !== null) {
            $this->tellTradesman($actor, $command);

            return new Result(Outcome::Rejected, null, ['code' => self::CLAIMS_CHANGED], $refusal);
        }

        $sent = $this->outbox->send(
            $actor,
            $command->subject->id,
            new ApprovedReply($command->proposalId, $input['reply'], $command->approvedBy),
            $this->origin(InitiatedBy::from($input['initiated_by']), $command->proposalId, $input['reply_to_input_id']),
            $command->idempotencyKey,
            $input['reply_to_input_id'],
            $input['channel'] ?? null,
        );
        if (self::hasClaims($input['reply'])) {
            app(ApprovedClaims::class)->recordApprovedOffers($command->companyId, $command->subject->id, (string) $input['reply_to_input_id'], $input['reply'], $sent, "{$command->idempotencyKey}:offers", Proposal::query()->whereKey($command->proposalId)->firstOrFail()->created_at?->toImmutable() ?? throw new LogicException('Návrh nemá čas vzniku.'));
        }

        return $sent;
    }

    /**
     * Řemeslník schválil a karta mu zmizela, takže se od Báry dozví, že odpověď neodešla. Klíč je
     * odvozený z ID návrhu: opakované zpracování zprávu nezdvojí. Když ji založit nejde, výjimka vrátí
     * transakci exekutora a událost se zpracuje znovu, takže se zpráva neztratí.
     */
    private function tellTradesman(Actor $actor, ApprovedCommand $command): void
    {
        $persona = app(AssistantPersonas::class)->of($command->companyId);
        $text = $persona->gender->pick('Tu odpověď jsem nakonec neposlala', 'Tu odpověď jsem nakonec neposlal')
            .', mezitím se změnilo, o co se opírala. '
            .$persona->tradesmanAddress->pick('Mrkneš na to?', 'Mrknete na to?');

        RaisedProposal::require(
            app(Proposals::class)->raise($actor, new RaiseProposal(NoticeType::NAME, $command->subject->type, $command->subject->id, ['text' => $text], "proposal:{$command->proposalId}:claims_changed")),
            'Zprávu řemeslníkovi o neodeslané odpovědi',
        );
    }

    private static function hasClaims(mixed $reply): bool
    {
        return is_array($reply) && ($reply['claims'] ?? []) !== [];
    }

    /** Tvrzený původ, pokud ho dovolí tah návrhu; jinak `assistant` (nejpřísnější hranice). */
    private function origin(InitiatedBy $claimed, string $proposalId, ?string $replyTo): InitiatedBy
    {
        $turnId = Proposal::query()->whereKey($proposalId)->value('turn_id');
        $allowed = is_string($turnId) ? $this->origins->allowed($turnId) : null;

        return $claimed === $allowed && ($claimed !== InitiatedBy::Reply || $replyTo !== null) ? $claimed : InitiatedBy::Assistant;
    }
}
