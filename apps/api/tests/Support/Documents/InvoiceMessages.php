<?php

namespace Tests\Support\Documents;

use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;
use App\Domain\Proposals\Execution\ProposalExecutor;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LogicException;

/** Karta „Vystavit a poslat“ a zpráva zákazníkovi s vystavenou fakturou (#277) v testech. */
final class InvoiceMessages
{
    /**
     * Vstup karty nad konceptem `$draft`, jak ho skládá založení karty, s výchozím kanálem zákazníka.
     *
     * @return array<string, mixed>
     */
    public static function cardInput(Company $company, string $draft, PaymentMethod $method = PaymentMethod::Cash): array
    {
        return CompanyContext::run($company->id, function () use ($draft, $method) {
            $document = Document::query()->findOrFail($draft);

            return InvoiceCardInput::of($document, $method, PaymentTerms::DEFAULT_DUE_DAYS, channel: InvoiceCardInput::defaultChannel($document));
        });
    }

    /**
     * Odchozí zprávy firmy zákazníkům v pořadí vzniku.
     *
     * @return list<RoomMessage>
     */
    public static function sent(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->orderBy('created_at')->orderBy('id')->get()->all());
    }

    /** Skutečná fronta odchozích zpráv místo záznamu z `Proposals::registerTestModules()`, bez rozeslání jobem. */
    public static function realOutbound(): void
    {
        Queue::fake();
        app()->bind(OutboundMessages::class, OutboundQueue::class);
    }

    /** Počet odkazů do portálu, které firma vydala. */
    public static function portalLinks(Company $company): int
    {
        return CompanyContext::run($company->id, fn () => DB::table('portal_links')->count());
    }

    /** Exekutor návrhů znovu zpracuje odpověď na kartu, jako po pádu před posunem konzumenta. */
    public static function reexecute(Company $company): void
    {
        CompanyContext::run($company->id, function () {
            $id = DB::table('domain_events')->where('type', 'proposal.answered')->value('id');
            $event = is_string($id) ? app(EventLog::class)->findById($id) : null;
            app(ProposalExecutor::class)->handle($event instanceof StoredEvent ? $event : throw new LogicException('Odpověď na kartu v logu není.'));
        });
    }
}
