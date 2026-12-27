<?php

namespace App\Domain\Assistant\Modes\Watcher;

use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ApologyNoSlots\ApologyNoSlotsOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ApologyTwoSlots\ApologyTwoSlotsOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AppointmentConfirmed\AppointmentConfirmedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ConfirmReminder\ConfirmReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceNextReminder\InvoiceNextReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\InvoiceReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\Outdated\InvoiceChangedWithdrawal;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\Outdated\WithdrawOutdatedReminderCards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\Outdated\WithdrawSupersededReminderCards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\RequestedInvoiceReminder;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\QuoteFollowUp\Outdated\WithdrawOutdatedQuoteFollowUpCards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\QuoteFollowUp\QuoteFollowUpOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReceiptConfirmation\Outdated\WithdrawOutdatedReceiptCards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReceiptConfirmation\ReceiptConfirmationOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\StillConfirming\StillConfirmingOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffers;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TomorrowConfirm\TomorrowConfirmOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\UnconfirmedTwoSlots\UnconfirmedTwoSlotsOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\WithdrawOutdatedAppointmentCards;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Proposals\Commands\SettleInvoiceReminder\InvoiceReminderDrafts;
use App\Domain\Proposals\Withdrawals\WithdrawalReasons;
use Illuminate\Support\ServiceProvider;

/**
 * Šablony, které smí poslat myšlení (`send_customer_template`, #227): registr {@see TemplateOffers} a jeho moduly.
 * Vyčleněné z `AssistantServiceProvider`, který přerostl strop délky (#1349); hodnota tagu ani chování registru
 * se nemění. Leží u Hlídače, jediného režimu s nástrojem: jádro Assistantu na moduly registrů neodkazuje
 * (NamedRegistryModulesTest). Nová šablona je nový modul v `Offers/<Šablona>` a registrace tady, i s tím, co šablona
 * potřebuje kolem (stažení zastaralé karty připomínky faktury, nabídky, zprávy o termínu nebo potvrzení přijetí a jeho důvod, připomínka na pokyn řemeslníka).
 */
final class TemplateOffersServiceProvider extends ServiceProvider
{
    /** Šablony, které smí poslat myšlení ({@see TemplateOffer}). */
    public const string TEMPLATE_OFFERS = 'assistant.template_offers';

    public function register(): void
    {
        $this->app->tag([TomorrowConfirmOffer::class, ReceiptConfirmationOffer::class, AppointmentConfirmedOffer::class, StillConfirmingOffer::class, ConfirmReminderOffer::class, ApologyTwoSlotsOffer::class, ApologyNoSlotsOffer::class, UnconfirmedTwoSlotsOffer::class, QuoteFollowUpOffer::class, InvoiceReminderOffer::class, InvoiceNextReminderOffer::class], self::TEMPLATE_OFFERS);
        TemplateOffers::bind($this->app, self::TEMPLATE_OFFERS);
        $this->app->tag([WithdrawOutdatedReminderCards::class, WithdrawSupersededReminderCards::class, WithdrawOutdatedQuoteFollowUpCards::class, WithdrawOutdatedAppointmentCards::class, WithdrawOutdatedReceiptCards::class], EventsServiceProvider::CONSUMERS);
        $this->app->tag([InvoiceChangedWithdrawal::class], WithdrawalReasons::TAG);
        $this->app->bind(InvoiceReminderDrafts::class, RequestedInvoiceReminder::class);
    }
}
