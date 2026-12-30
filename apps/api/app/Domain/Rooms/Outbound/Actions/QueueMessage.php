<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;
use App\Domain\Rooms\Outbound\Events\MessageQueued;
use App\Domain\Rooms\Outbound\Limits\OutboundLimits;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\RefuseOutbound;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Outbound\Undelivered\UndeliveredMessages;
use App\Domain\Rooms\Outbound\UndoWindow;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\Outbound\Windows\WindowQuestion;
use App\Domain\Rooms\ReturnedAssignment;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use App\Domain\Rules\Authorization\Consent;
use Carbon\CarbonImmutable;

/**
 * Zařadí odchozí zprávu parťáka, nebo řemeslníka, který píše sám (#180), do místnosti ve stavu
 * `queued` (agregát zpráva, §9.4).
 * Odešle ji až dispečer po commitu: po konci okna na vrácení ({@see UndoWindow}: mail a SMS 1 minuta,
 * jinak hned) a u zahajované zprávy po konci tichých hodin. Stejně počká zpráva, kterou řemeslník
 * v noci poslal „Ráno v …“ (`waitsForWindow`, #465), a do té doby jde vrátit.
 * Strop zahajovaných zpráv počítá odeslané zprávy, hlídá ho až převzetí ({@see OutboundLimits}).
 *
 * Zákazníkovi se zákazem kontaktu (#1038) neodejde zpráva s původem, který zákaz drží: odmítnutí
 * `contact_refused` ({@see CustomerStop}); zahajovaná zpráva, kterou zakazuje dohoda „nikdy nezahajuj“ (#260), odmítnutí
 * `agreement_forbids`.
 * Režim „mluvím jen já“ pustí jen obsah, který smí ven bez řemeslníka (šablona předání,
 * schválená odpověď); jiný odmítne `silent_mode`. Jestli zpráva ven smí, uloží řádek
 * (`allowed_when_silent`, #1175): režim zapnutý po zařazení zprávu zastaví až při převzetí
 * ({@see ClaimMessage::SILENT_MODE}). Zprávu, kterou zahajuje Bára sama (`held_as_assistant`), drží zákaz a dohoda podle
 * původu `assistant` ({@see CustomerStop::rulesOrigin()}, #2064) a řádek to nese do převzetí.
 */
final readonly class QueueMessage implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    /**
     * Tatáž nedoručená zpráva mezitím znovu jinudy odešla ({@see UndeliveredMessages::resent()}): Hlídač a řemeslník ji poslali
     * naráz. Pod zámkem místnosti projde první, druhá dostane odmítnutí.
     */
    public const string ALREADY_RESENT = 'already_resent';

    /** TODO(#746): text pro model bez evalu. */
    public const string ALREADY_RESENT_REASON = 'Tahle zpráva se zákazníkovi mezitím poslala znovu jinudy, podruhé nejde.';

    public function __construct(
        public string $roomId,
        public string $channel,
        /** Vstup, na který zpráva odpovídá; `null` u první zprávy na zapsaný kontakt člověka (#1921). */
        public ?string $replyToId,
        public string $body,
        public InitiatedBy $initiatedBy,
        public bool $allowedWhenSilent,
        public string $idempotencyKey,
        public string $sendWindow,
        public ?CarbonImmutable $validUntil = null,
        public ?string $template = null,
        public ?string $proposalId = null,
        public ?string $approvedBy = null,
        /** Za koho zpráva mluví: parťák, nebo řemeslník, který píše sám (#180). */
        public AuthorKind $author = AuthorKind::Assistant,
        /** Počká na okno zpráv a zeď i bez původu, který tiché hodiny drží: řemeslník zvolil „Ráno v …“ (#465). */
        public bool $waitsForWindow = false,
        /** Člen firmy, který zprávu napsal sám; výloha ho podepíše (#1211). */
        public ?string $authorUserId = null,
        /** @var list<array<string, mixed>>|null tvrzení odpovědi parťáka, jak prošla kontrolou (#793) */
        public ?array $claims = null,
        /** Oblast vlastního textu, kterou označila Bára (#260); u šablony platí její téma. */
        public ?string $topic = null,
        /** Druh odkazu šablony a jeho záznam (#277); adresu text nenese, složí ji až odeslání ({@see MessageLinks}). */
        public ?string $linkKind = null,
        public ?string $linkRef = null,
        /** Zprávu zahajuje Bára sama, i na pokyn řemeslníka ({@see CustomerStop::rulesOrigin()}, #2064). */
        public bool $heldAsAssistant = false,
        /** Nedoručená zpráva, kterou tahle posílá znovu jinudy ({@see self::ALREADY_RESENT}, #2064). */
        public ?string $resendOf = null,
        /** Zakázka, o které zpráva mluví (ze záznamu nebo z myšlení nad zakázkou, #137); zákaz na jejím rozsahu ji pak drží při zařazení i převzetí. */
        public ?string $jobId = null,
        /** Kdo zprávu pustil, když to odesílatel ví; úkon zprávy ho nese ({@see MessageActs::queued()}). */
        public ?Consent $consent = null,
    ) {}

    public function customerId(): ?string
    {
        return RoomCustomer::of($this->roomId);
    }

    public function handle(ActionContext $context): array
    {
        $room = AggregateLookup::find(Room::class, $this->roomId);
        // Nastavení před místností: okno se čte pod sdíleným zámkem, změna nastavení počká (L-2).
        OutboundSettingsLock::shared($context);
        // Zákazník místnosti před místností, ve stejném pořadí jako sloučení lidí (lidé, pak místnosti, #1113): zpráva,
        // která by držela místnost a teprve pak čekala na člověka, by se sloučením (drží člověka, čeká na místnost)
        // skončila deadlockem. Sloučeného zákazníka zpráva neodmítne, vede za ním na výsledného.
        $customer = RoomCustomer::of($room->id);
        $person = $customer === null ? null : UnmergedPerson::shareCurrent($customer);
        if ($person !== null) {
            UnmergedPerson::refuseErased($person);
        }
        $room = RoomRecords::lockPath($context, $room);
        // Přiřazení místnosti bez člověka mezi čtením zákazníka a zámkem: člověk by se zamykal až po místnosti.
        if ($room->person_id !== $person?->id) {
            throw new Rejection(RefuseOutbound::ROOM_ASSIGNED, 'Místnost mezitím dostala člověka, odpověď neodejde.');
        }

        // Pod zámkem místnosti: vrácení je buď hotové a odpověď tahu, který předběhlo, neodejde, nebo počká na ni (#692).
        $turnId = TurnKey::turnId($this->idempotencyKey);
        if ($turnId !== null && ReturnedAssignment::overtook($room->id, $turnId)) {
            throw new Rejection(RefuseOutbound::ASSIGNMENT_RETURNED, 'Přiřazení se mezitím vrátilo, odpověď už neplatí.');
        }

        // Po vrácení přiřazení už vstup nemusí patřit místnosti, kterou před zámkem vybral outbox.
        $input = $this->replyToId === null ? null : app(RoomTimeline::class)->replyInput($room->id, $this->replyToId);
        if ($this->replyToId !== null && $input === null) {
            throw new Rejection(RefuseOutbound::INPUT_GONE, 'Zpráva od zákazníka, na kterou to navazovalo, už tu není.');
        }
        // Kontaktní osoba, které odpověď patří, mohla být mezitím vymazaná (#1569); výmaz drží zámek téhle místnosti.
        if ($input?->author !== null) {
            UnmergedPerson::refuseErased($input->author);
        }

        $origin = app(MessageOrigins::class)->of($this->initiatedBy);
        // Zákaz kontaktu, dohoda „nikdy nezahajuj“ a režim „mluvím jen já“ (#1038, #260, #1175): stejná kontrola jako při převzetí.
        $topic = CustomerStop::storedTopic($this->template, $this->topic);
        $about = $this->jobId === null ? null : Job::ref($this->jobId);
        $act = app(MessageActs::class)->queued($room->id, $origin, $this->heldAsAssistant, CustomerStop::released($this->heldAsAssistant, $this->allowedWhenSilent), $this->template, $this->topic, $this->replyToId, $about, $this->consent, $this->jobConfirmed());
        $stop = CustomerStop::queued($room->id, $origin, $this->heldAsAssistant, $this->allowedWhenSilent, $this->replyToId, $act);
        if ($stop !== null) {
            throw new Rejection($stop->reason, $stop->text);
        }
        if ($this->resendOf !== null && app(UndeliveredMessages::class)->resent(AggregateLookup::find(RoomMessage::class, $this->resendOf), RoomRedirect::merged($room->id), $this->body)) {
            throw new Rejection(self::ALREADY_RESENT, self::ALREADY_RESENT_REASON);
        }

        $company = Company::current();
        // Jedno čtení hodin databáze (#756 A5): okno na vrácení, tiché hodiny i den firmy z téhož okamžiku jako pořadí místnosti.
        $now = app(RoomTimeline::class)->clock();
        $window = app(MessageWindows::class)->get($this->sendWindow);
        $heldUntil = $this->waitsForWindow || $origin->heldByQuietHours()
            ? app(QuietHours::class)->heldUntil($company, $now, $window->of($company), $this->validUntil)
            : null;

        $message = RoomMessage::query()->create([
            'room_id' => $room->id,
            'job_id' => $this->jobId,
            'direction' => MessageDirection::Outbound,
            'author_kind' => $this->author,
            'channel' => app(Channels::class)->get($this->channel)->name(),
            'body' => $this->body,
            'reply_to_id' => $this->replyToId,
            'status' => OutboundStatus::Queued,
            'initiated_by' => $this->initiatedBy,
            'allowed_when_silent' => $this->allowedWhenSilent,
            'held_as_assistant' => $this->heldAsAssistant,
            'dispatch_after' => app(UndoWindow::class)->endsAt($this->channel, $now),
            'held_until' => $heldUntil,
            'send_window' => $this->sendWindow,
            'attempt' => 1,
            'valid_until' => $this->validUntil,
            'local_date' => (string) $company->timezone->localDate($now),
            'idempotency_key' => $this->idempotencyKey,
            'template' => $this->template,
            'proposal_id' => $this->proposalId,
            'approved_by' => $this->approvedBy,
            'author_user_id' => $this->authorUserId,
            'claims' => $this->claims,
            'topic' => $topic,
            'act' => $act === null ? null : MessageActs::stored($act),
            'link_kind' => $this->linkKind,
            'link_ref' => $this->linkRef,
        ]);
        $context->record(MessageQueued::class, $message->id, ['room_id' => $room->id, 'person_id' => $room->person_id, 'channel' => $message->channel, 'initiated_by' => $this->initiatedBy->value, 'author' => $this->author->value]);

        if ($message->held_until !== null) {
            app(WindowQuestion::class)->askIfHeld($context, $company, $window, $message, $now);
        }

        return [
            'message_id' => $message->id,
            'room_id' => $room->id,
            'status' => OutboundStatus::Queued->value,
            ...DispatchMessage::times($message),
        ];
    }

    /** Zakázku vlastního textu potvrdil řemeslník na kartě, nebo ji potvrzenou nese zpráva, kterou tahle posílá znovu. */
    private function jobConfirmed(): bool
    {
        return $this->approvedBy !== null || ($this->resendOf !== null && MessageActs::confirmed(AggregateLookup::find(RoomMessage::class, $this->resendOf)));
    }
}
