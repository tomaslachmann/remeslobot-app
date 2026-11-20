<?php

namespace App\Domain\Proposals\Commands\CustomerReply;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\AnswersCustomerMessage;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DecisionWords;
use App\Domain\Proposals\Commands\DescribesDecision;
use App\Domain\Proposals\Commands\FailureFactsCommand;
use App\Domain\Proposals\Commands\OffersMorning;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Morning\MorningSend;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Json\JsonObjects;
use App\Support\Memo\ScopedMemo;
use Carbon\CarbonImmutable;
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
 * schvalujícímu se Bára ozve v jeho rozhovoru (#823). Port se bere z kontejneru až tady: ověření sahá na scoped služby a příkaz
 * drží registr, který žije celý běh workeru (`TurnToolsGraphTest`).
 *
 * V noci nabídne vedle „Poslat“ i „Ráno v …“ ({@see OffersMorning}, #465): odpověď pak počká na začátek
 * okna zpráv firmy jako držená tichými hodinami a do té doby jde vrátit. Ráno se nepřeověřuje, odejde
 * i když zákazník mezitím napsal (rozhodnutí zakladatele 18. 11. 2026: „Nepřeověřovat“).
 */
final readonly class CustomerReplyCommand implements AnswersCustomerMessage, DescribesDecision, FailureFactsCommand, OffersMorning
{
    public const string NAME = 'customer_reply';

    /** Kód odmítnutí odpovědi, jejíž tvrzení mezi kartou a schválením přestala platit (#630). */
    public const string CLAIMS_CHANGED = 'claims_changed';

    public function __construct(private CustomerOutbox $outbox, private TurnOrigins $origins, private Channels $channels, private MessageOrigins $messageOrigins) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Příkaz pro odpověď na kartě: jediné místo, kde se skládá jeho vstup. UUID v tvrzeních ukládá malými písmeny
     * jako odchozí zprávy, aby čekající kartu s tvrzením šlo najít přesnou shodou (#793).
     *
     * @param  array<string, mixed>  $reply  odpověď v tvaru `reply_customer`
     */
    public static function call(InitiatedBy $initiatedBy, array $reply, ?string $replyToInputId): CommandCall
    {
        $claims = JsonObjects::listed($reply['claims'] ?? null);
        $stored = $claims === [] ? $reply : [...$reply, 'claims' => JsonObjects::canonicalUuids($claims)];

        return new CommandCall(self::NAME, ['initiated_by' => $initiatedBy->value, 'reply' => $stored, 'reply_to_input_id' => $replyToInputId]);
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
            return new Result(Outcome::Rejected, null, ['code' => self::CLAIMS_CHANGED], $refusal);
        }

        $origin = $this->origin(InitiatedBy::from($input['initiated_by']), $command->proposalId, $input['reply_to_input_id']);
        $sent = $this->outbox->send(
            $actor,
            $command->subject->id,
            new ApprovedReply($command->proposalId, $input['reply'], $command->approvedBy, $this->messageOrigins->of($origin)->writtenByTradesman()),
            $origin,
            $command->idempotencyKey,
            $input['reply_to_input_id'],
            $input['channel'] ?? null,
            waitsForWindow: ($command->answer[self::ANSWER] ?? false) === true,
        );
        if (self::hasClaims($input['reply'])) {
            app(ApprovedClaims::class)->recordApprovedOffers($command->companyId, $command->subject->id, (string) $input['reply_to_input_id'], $input['reply'], $sent, "{$command->idempotencyKey}:offers", Proposal::query()->whereKey($command->proposalId)->firstOrFail()->created_at?->toImmutable() ?? throw new LogicException('Návrh nemá čas vzniku.'));
        }

        return $sent;
    }

    /**
     * Ráno jen u odpovědi, kterou tiché hodiny samy nedrží (odpověď zákazníkovi, zpráva na pokyn
     * řemeslníka): zprávu Hlídače (`assistant`) drží i bez volby, „Poslat“ by tedy znamenalo totéž.
     * Původ se určí stejně jako při odeslání ({@see self::allowedIn()}). Okno je okno schválené odpovědi. Výpočet
     * se bere z kontejneru až tady: sahá na svátky, scoped službu, a příkaz drží registr celý běh workeru.
     */
    public function morning(array $input, Proposal $proposal): ?CarbonImmutable
    {
        $claimed = $input['initiated_by'] ?? null;
        $claimed = is_string($claimed) ? InitiatedBy::tryFrom($claimed) : null;
        if ($claimed === null) {
            return null;
        }
        $at = app(MorningSend::class)->at(self::company($proposal->company_id), ApprovedReply::WINDOW);
        $replyTo = $input['reply_to_input_id'] ?? null;

        return $at === null || $this->messageOrigins->of($this->allowedIn($proposal->turn_id, $claimed, is_string($replyTo) ? $replyTo : null))->heldByQuietHours() ? null : $at;
    }

    public function ensureMorningPossible(Proposal $proposal): void
    {
        if (app(MorningSend::class)->closed(self::company($proposal->company_id), ApprovedReply::WINDOW)) {
            throw new Rejection(ClaimMessage::INITIATION_CLOSED, 'Řemeslník parťákovi zahajování zpráv vypnul, ráno není kdy poslat.');
        }
    }

    public function failureFacts(array $calls): array
    {
        $rooms = RoomCustomer::ofRooms(array_values(array_unique(array_map(
            fn (array $call): string => $call['subject']->id,
            $calls,
        ))));
        $facts = [];
        foreach ($calls as $id => $call) {
            $customer = $rooms[$call['subject']->id]['customer'] ?? null;
            $name = $customer?->shownName();
            try {
                $reply = PayloadFields::object($call['input'], 'reply', 'invalid_payload');
            } catch (Rejection) {
                $reply = [];
            }
            $text = $reply['text'] ?? null;
            $approved = is_string($text) && trim($text) !== '' ? CustomerMessages::shortened($text, ApprovedMessages::MAX_LENGTH) : null;
            $facts[$id] = [
                ...($name === null ? [] : ['customer' => $name]),
                ...($approved === null ? [] : ['approved_message' => $approved]),
                // Zkrácený text Bára nesmí převyprávět jako celý.
                ...($approved !== null && $approved !== $text ? ['approved_message_truncated' => true] : []),
            ];
        }

        return $facts;
    }

    /** Tvary jména jsou data od modelu; bez 4. pádu jméno stojí samo v závorce a nic se neskloňuje. */
    public function decisionWords(SubjectRef $subject): DecisionWords
    {
        $customer = RoomCustomer::ofRooms([$subject->id])[$subject->id]['customer'] ?? null;
        $name = $customer?->shownName();
        $whom = $customer?->name_forms['accusative'] ?? ($name === null ? 'zákazníka' : "zákazníka ({$name})");

        return new DecisionWords("Odpověď pro {$whom}", 'schválenou', 'zamítnutou', 'zrušenou', 'odeslat se ji nepovedlo');
    }

    private static function hasClaims(mixed $reply): bool
    {
        return is_array($reply) && ($reply['claims'] ?? []) !== [];
    }

    /** Tvrzený původ, pokud ho dovolí tah návrhu; jinak `assistant` (nejpřísnější hranice). */
    private function origin(InitiatedBy $claimed, string $proposalId, ?string $replyTo): InitiatedBy
    {
        $turnId = Proposal::query()->whereKey($proposalId)->value('turn_id');

        return $this->allowedIn(is_string($turnId) ? $turnId : null, $claimed, $replyTo);
    }

    /** Tvrzený původ, pokud ho dovolí tah `$turnId`; ve výpisu se tah ptá jednou ({@see ScopedMemo}). */
    private function allowedIn(?string $turnId, InitiatedBy $claimed, ?string $replyTo): InitiatedBy
    {
        $allowed = $turnId === null ? null : ScopedMemo::remember(TurnOrigins::class.":{$turnId}", fn (): ?InitiatedBy => $this->origins->allowed($turnId));

        return $claimed === $allowed && ($claimed !== InitiatedBy::Reply || $replyTo !== null) ? $claimed : InitiatedBy::Assistant;
    }

    /** Firma návrhu; ve výpisu se čte jednou ({@see ScopedMemo}). */
    private static function company(string $companyId): Company
    {
        return ScopedMemo::remember(Company::class.":{$companyId}", fn (): Company => Company::query()->findOrFail($companyId));
    }
}
