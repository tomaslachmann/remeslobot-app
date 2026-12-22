<?php

namespace App\Domain\Sms\Drivers\Vonage\Inbound;

use App\Domain\Company\Membership;
use App\Domain\Company\Numbers\AssistantNumbers;
use App\Domain\Rooms\Deliveries\InboundDelivery;
use App\Domain\Rooms\Inbox;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;

/**
 * Adaptér příchozí SMS z Vonage (#241, šev 1): webhook převede na zprávu, najde firmu podle čísla
 * parťáka, na které SMS přišla, a předá ji `Inbox`. Dál je všechno společné s výlohou: párování
 * odesílatele, místnost, tah v režimu `customer`, odpověď a stropy.
 *
 * Firmu určí evidence doručení ({@see InboundDelivery}): opakovaný webhook jde do firmy, která
 * zprávu dostala poprvé, i když se číslo mezitím přidělilo jinam. Druhou zprávu pak zastaví unikát
 * `(company_id, provider, provider_message_id)` v `Inbox` (ADR 0038). Do logu nejdou čísla ani text.
 *
 * Číslo parťáka patří firmě, ne členovi. Soukromý kontakt se proto pozná podle kontaktů nejstaršího vlastníka
 * ({@see Membership::eldestOwner()}), za kterého parťák jedná i jinde (#238).
 */
final readonly class VonageInbox
{
    public function __construct(
        private AssistantNumbers $numbers,
        private Inbox $inbox,
    ) {}

    /**
     * Přijme webhook. `false` jen tehdy, když číslo, na které SMS přišla, nepatří žádné firmě: nic se
     * nezapsalo a Vonage má doručení zopakovat. Jinak `true`, i když se nic nezapsalo, protože opakování
     * nepomůže (tělo není příchozí SMS, SMS z čísla parťáka) nebo zpráva už v místnosti je.
     *
     * @param  array<mixed>  $payload  tělo webhooku s ověřeným podpisem
     */
    public function receive(array $payload): bool
    {
        $sms = VonageInboundSms::fromPayload($payload);
        if ($sms === null) {
            Log::warning('Webhook Vonage není příchozí SMS; nic se nezapsalo.', ['channel' => is_string($payload['channel'] ?? null) ? $payload['channel'] : null]);

            return true;
        }

        // Ochrana proti smyčce: odpověď Báry z čísla parťáka se do místnosti nevrací.
        $sender = $sms->senderNumber();
        if ($sender !== null && $this->numbers->companyFor($sender) !== null) {
            Log::warning('Příchozí SMS z čísla parťáka se nepřijímá.');

            return true;
        }

        $companyId = InboundDelivery::companyFor(VonageInboundSms::PROVIDER, $sms->messageUuid, $this->numbers->companyFor($sms->to));
        if ($companyId === null) {
            // Stopa pro dohledání: ID zprávy u Vonage a naše číslo, nic ze zprávy ani od odesílatele.
            Log::warning('Příchozí SMS na číslo, které nepatří žádné firmě; Vonage ji zopakuje.', ['message_uuid' => $sms->messageUuid, 'to' => $sms->to]);

            return false;
        }

        $owner = CompanyContext::run($companyId, fn () => Membership::eldestOwner($companyId));
        $received = $this->inbox->receive($companyId, $sms->toIncomingMessage($owner));
        if ($received->rejected !== null) {
            Log::warning('Příchozí SMS odmítnuta příjmem zpráv.', ['company_id' => $companyId, 'code' => $received->rejected]);
        }

        return true;
    }
}
