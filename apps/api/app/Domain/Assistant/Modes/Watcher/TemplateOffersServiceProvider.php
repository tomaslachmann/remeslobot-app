<?php

namespace App\Domain\Assistant\Modes\Watcher;

use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ApologyNoSlots\ApologyNoSlotsOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ApologyTwoSlots\ApologyTwoSlotsOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AppointmentConfirmed\AppointmentConfirmedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ConfirmReminder\ConfirmReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\InvoiceReminderOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReceiptConfirmation\ReceiptConfirmationOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\StillConfirming\StillConfirmingOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffers;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TomorrowConfirm\TomorrowConfirmOffer;
use Illuminate\Support\ServiceProvider;

/**
 * Šablony, které smí poslat myšlení (`send_customer_template`, #227): registr {@see TemplateOffers} a jeho moduly.
 * Vyčleněné z `AssistantServiceProvider`, který přerostl strop délky (#1349); hodnota tagu ani chování registru
 * se nemění. Leží u Hlídače, jediného režimu s nástrojem: jádro Assistantu na moduly registrů neodkazuje
 * (NamedRegistryModulesTest). Nová šablona je nový modul v `Offers/<Šablona>` a registrace tady.
 */
final class TemplateOffersServiceProvider extends ServiceProvider
{
    /** Šablony, které smí poslat myšlení ({@see TemplateOffer}). */
    public const string TEMPLATE_OFFERS = 'assistant.template_offers';

    public function register(): void
    {
        $this->app->tag([TomorrowConfirmOffer::class, ReceiptConfirmationOffer::class, AppointmentConfirmedOffer::class, StillConfirmingOffer::class, ConfirmReminderOffer::class, ApologyTwoSlotsOffer::class, ApologyNoSlotsOffer::class, InvoiceReminderOffer::class], self::TEMPLATE_OFFERS);
        TemplateOffers::bind($this->app, self::TEMPLATE_OFFERS);
    }
}
