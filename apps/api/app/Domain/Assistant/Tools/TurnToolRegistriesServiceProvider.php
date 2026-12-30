<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\ClaimChecks\MessageRecords;
use App\Domain\Assistant\Tools\Remember\Subjects\Job\JobSubject;
use App\Domain\Assistant\Tools\Remember\Subjects\None\NoSubject;
use App\Domain\Assistant\Tools\Remember\Subjects\Person\PersonSubject;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubjects;
use App\Domain\Assistant\Tools\Remember\Subjects\Tradesman\TradesmanSubject;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime\AcceptedTimeClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Agreement\AgreementClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CorrectsMessage\CorrectsMessageClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\DatedTopic\DatedTopicClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\EarlierClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Complaint\ComplaintTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Discount\DiscountTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\HandoffTopics;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Other\OtherTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Payment\PaymentTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\WorkDate\WorkDateTopic;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Info\InfoClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\InvoiceLines\InvoiceLinesClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\PublicProfile\PublicProfileClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\QuoteClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\QuoteAcceptanceLink\QuoteAcceptanceLinkClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedDiscount\RelayedDiscountClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedTerms\RelayedTermsClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Slot\SlotClaim;
use Illuminate\Support\ServiceProvider;

/**
 * Registry, které patří nástrojům parťáka: subjekty paměti nástroje `remember`, druhy tvrzení `reply_customer` a
 * témata předání. Vyčleněné z {@see TurnToolsServiceProvider}, který přerostl strop délky; hodnoty tagů (konstanty
 * zůstávají u modulu tahu) ani chování registrů se nemění. Nový druh je nový modul a registrace tady.
 */
final class TurnToolRegistriesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([PersonSubject::class, JobSubject::class, TradesmanSubject::class, NoSubject::class], AssistantServiceProvider::REMEMBER_SUBJECTS);
        RememberSubjects::bind($this->app, AssistantServiceProvider::REMEMBER_SUBJECTS);
        $this->app->tag([InfoClaim::class, PublicProfileClaim::class, PriceClaim::class, SlotClaim::class, FreeWindowClaim::class, AppointmentClaim::class, AcceptedTimeClaim::class, QuoteClaim::class, QuoteAcceptanceLinkClaim::class, InvoiceClaim::class, InvoiceLinesClaim::class, DatedTopicClaim::class, HandoffClaim::class, RelayedTermsClaim::class, RelayedDiscountClaim::class, CorrectsMessageClaim::class, AgreementClaim::class], AssistantServiceProvider::CLAIM_KINDS);
        ClaimKinds::bind($this->app, AssistantServiceProvider::CLAIM_KINDS);
        $this->app->bind(MessageRecords::class, EarlierClaims::class);
        $this->app->tag([DiscountTopic::class, ComplaintTopic::class, WorkDateTopic::class, PaymentTopic::class, OtherTopic::class], AssistantServiceProvider::HANDOFF_TOPICS);
        HandoffTopics::bind($this->app, AssistantServiceProvider::HANDOFF_TOPICS);
    }
}
