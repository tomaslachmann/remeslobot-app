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
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\RemindableInvoice;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use Illuminate\Database\Eloquent\Collection;

/**
 * Faktura se změnila (zapsaná nebo stornovaná platba, vystavený dobropis) a čekající karta s připomínkou její platby
 * (#53) by chtěla starou částku: Bára ji stáhne, ať řemeslník neschvaluje, co neodejde (živá zkouška #2074). Platí totéž
 * pravidlo jako při schválení karty ({@see TemplateDraft::refusal()}): šablona z aktuální faktury musí vyjít přesně
 * jako text na kartě; karta, se kterou se nic nestalo (platba jiné faktury, storno, po kterém zbývá totéž), čeká dál,
 * i když ji drží poznámka zákazníka o penězích (#1522).
 * Zaplacenou fakturu nabídka znovu nepřipomene, s novým zbytkem ji Bára může poslat hned (karta už nečeká).
 *
 * Stažení nese důvod ({@see InvoiceChangedWithdrawal}) za toho, kdo změnu zapsal: Bára to uvidí v jeho rozhovoru v dalším
 * tahu a nic mu kvůli tomu nepíše. Změna bez uživatele (systém) nese týž důvod za vlastníka rozhovoru karty
 * ({@see WithdrawProposal}). Konzument logu: stažení má klíč
 * události a karty, opakování nic nezdvojí; souběh s ťuknutím rozhodne podmíněný zápis akce stažení.
 */
final readonly class WithdrawOutdatedReminderCards implements Consumer
{
    public function __construct(private Actions $actions, private TemplateDraft $drafts) {}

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
            if ($this->drafts->refusal($event->companyId, $card->id, $reply) !== TemplateDraft::CHANGED) {
                continue;
            }
            $actor = $for === null ? Actor::assistant($event->companyId) : Actor::assistantFor($event->companyId, $for);
            $this->actions->run($actor, new WithdrawProposal($card->id, withdrawal: $this->reason($invoice)), "invoice_changed:{$event->id}:withdraw:{$card->id}");
        }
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
            ->where('payload->command->input->reply->template', InvoiceReminderTemplate::NAME)
            // ID v kartě ukládá `RecordAddress::idOf()` malými písmeny, stejně jako je čte log z `uuid`.
            ->where('payload->command->input->reply->ids->invoice', $invoice)
            ->orderBy('created_at')->get();
    }

    /** @return array{reason: string, facts: array<string, mixed>} co na faktuře zbývá teď */
    private function reason(string $invoice): array
    {
        $document = RemindableInvoice::find($invoice);
        $claim = $document === null ? null : RemindableInvoice::claim($document, Company::current()->timezone->localDate(now()));

        return InvoiceChangedWithdrawal::of($document === null ? null : IssuedPayment::numberOf($document), $claim === null ? null : SpokenAmount::of($claim->outstanding));
    }
}
