<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\Outdated;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Events\DocumentIssued;
use App\Domain\Documents\Events\PaymentRecorded;
use App\Domain\Documents\Events\PaymentReversed;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderClaim;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\Next\InvoiceNextReminderTemplate;
use App\Domain\Documents\Messages\Reminder\RemindableInvoice;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\CustomerPaymentQuestions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use Illuminate\Database\Eloquent\Collection;

/**
 * Faktura se změnila (zapsaná nebo stornovaná platba, vystavený dobropis) a čekající karta s připomínkou její platby
 * (#53) by chtěla starou částku: Bára ji stáhne, ať řemeslník neschvaluje, co neodejde (živá zkouška #2074). Platí totéž
 * pravidlo jako při schválení karty ({@see TemplateDraft::outdated()}): šablona z aktuální faktury musí vyjít přesně
 * jako text na kartě; karta, se kterou se nic nestalo (platba jiné faktury, storno, po kterém zbývá totéž), čeká dál,
 * i když ji drží otázka na platbu (#1522). Stejně stáhne čekající otázku „zaplatil?“ na fakturu, na které po změně
 * nic nezbývá (#1522).
 * Zaplacenou fakturu nabídka znovu nepřipomene, s novým zbytkem ji Bára může poslat hned (karta už nečeká).
 *
 * Stažení nese důvod ({@see InvoiceChangedWithdrawal}) za toho, kdo změnu zapsal: Bára to uvidí v jeho rozhovoru v dalším
 * tahu a nic mu kvůli tomu nepíše. Změna bez uživatele (systém) nese týž důvod za vlastníka rozhovoru karty
 * ({@see WithdrawProposal}). Konzument logu: stažení má klíč
 * události a karty, opakování nic nezdvojí; souběh s ťuknutím rozhodne podmíněný zápis akce stažení.
 */
final readonly class WithdrawOutdatedReminderCards implements Consumer
{
    public function __construct(private Actions $actions, private TemplateDraft $drafts, private CustomerPaymentQuestions $questions) {}

    public function name(): string
    {
        return 'assistant.withdraw_outdated_reminder_cards';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $invoice = $this->invoiceOf($event);
        if ($invoice === null) {
            return;
        }
        // Kdo změnu zapsal, je aktér události; za uživatele jedná podle jediného pravidla aktéra.
        $author = new Actor(ActorKind::from($event->actorKind), $event->companyId, $event->actorId);
        $for = $author->actsForUser() ? $author->id : null;
        foreach ($this->pending($invoice) as $card) {
            /** @var array<string, mixed> $reply hledání karet výš hlídá odpověď se šablonou */
            $reply = data_get($card->payload, 'command.input.reply');
            if (! $this->drafts->outdated($event->companyId, $card->id, $reply)) {
                continue;
            }
            $this->withdraw($event, $for, $card->id, $invoice);
        }
        // Otázka „zaplatil?“ na fakturu, kterou mezitím zaplatil jinudy, už není na co odpovídat (#1522): nezůstane viset
        // ani dál držet připomínky jiných faktur zákazníka.
        if (RemindableInvoice::find($invoice) !== null && $this->claim($invoice) === null) {
            foreach ($this->questions->waitingOn($invoice)->orderBy('created_at')->pluck('id') as $question) {
                $this->withdraw($event, $for, $question, $invoice);
            }
        }
    }

    /** Stáhne kartu `$cardId` s důvodem „faktura se změnila“ za toho, kdo změnu zapsal (`$for`), jinak bez uživatele. */
    private function withdraw(StoredEvent $event, ?string $for, string $cardId, string $invoice): void
    {
        $actor = $for === null ? Actor::assistant($event->companyId) : Actor::assistantFor($event->companyId, $for);
        $this->actions->run($actor, new WithdrawProposal($cardId, withdrawal: $this->reason($invoice)), "invoice_changed:{$event->id}:withdraw:{$cardId}");
    }

    /** Faktura, které se změnil zbytek: z platby nebo storna platby, u dobropisu jeho faktura; jinak `null`. */
    private function invoiceOf(StoredEvent $event): ?string
    {
        if ($event->is(PaymentRecorded::class) || $event->is(PaymentReversed::class)) {
            $id = $event->payload['document_id'] ?? null;

            return is_string($id) ? $id : null;
        }
        $original = $event->is(DocumentIssued::class) ? Document::query()->whereKey($event->aggregateId)->value('original_document_id') : null;

        return is_string($original) ? $original : null;
    }

    /**
     * Čekající karty s připomínkou faktury `$invoice` ve firmě z kontextu.
     *
     * @return Collection<int, Proposal>
     */
    private function pending(string $invoice): Collection
    {
        return Proposal::query()->where('type', ApprovalType::NAME)->where('status', ProposalStatus::Pending)
            ->where('payload->command->type', CustomerReplyCommand::NAME)
            ->whereIn('payload->command->input->reply->template', [InvoiceReminderTemplate::NAME, InvoiceNextReminderTemplate::NAME])
            // ID v kartě ukládá `RecordAddress::idOf()` malými písmeny, stejně jako je čte log z `uuid`.
            ->where('payload->command->input->reply->ids->invoice', $invoice)
            ->orderBy('created_at')->get();
    }

    /** @return array{reason: string, facts: array<string, mixed>} co na faktuře zbývá teď */
    private function reason(string $invoice): array
    {
        $document = RemindableInvoice::find($invoice);
        $claim = $this->claim($invoice);

        return InvoiceChangedWithdrawal::of($document === null ? null : IssuedPayment::numberOf($document), $claim === null ? null : SpokenAmount::of($claim->outstanding));
    }

    /** Tvrzení připomínky faktury `$invoice` k dnešku firmy; `null`, když na ní nic nezbývá nebo není vystavená. */
    private function claim(string $invoice): ?InvoiceReminderClaim
    {
        $document = RemindableInvoice::find($invoice);

        return $document === null ? null : RemindableInvoice::claim($document, Company::current()->timezone->localDate(now()));
    }
}
