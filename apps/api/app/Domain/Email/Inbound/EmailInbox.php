<?php

namespace App\Domain\Email\Inbound;

use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Rooms\Deliveries\InboundDelivery;
use App\Domain\Rooms\Inbox;
use Illuminate\Support\Facades\Log;

/**
 * Příjem e-mailu na adresu parťáka (#242, šev 1), stejnou cestou jako příchozí SMS (#241): najde firmu podle adresy, na
 * kterou e-mail přišel, a předá zprávu `Inbox`. Párování odesílatele, místnost, karanténa a tah jsou společné.
 *
 * E-mail na parťáky dvou firem dostane každá firma zvlášť. Firmu určí evidence doručení ({@see InboundDelivery}) pro
 * zprávu a adresu: opakovaný webhook jde do firmy, která zprávu dostala poprvé. Druhou zprávu pak zastaví unikát
 * `(company_id, provider, provider_message_id)` v `Inbox` (ADR 0038). Do logu nejdou adresy, předmět ani text.
 */
final readonly class EmailInbox
{
    public function __construct(
        private AssistantAddresses $addresses,
        private EmailDriver $driver,
        private Inbox $inbox,
    ) {}

    /**
     * Přijme e-mail z ověřeného webhooku. `false` jen tehdy, když žádná adresa příjemce nepatří žádné firmě: nic se
     * nezapsalo a poskytovatel má doručení zopakovat. Jinak `true`, i když se nic nezapsalo, protože opakování
     * nepomůže (e-mail od parťáka, prázdný e-mail) nebo zpráva už v místnosti je.
     */
    public function receive(InboundEmail $email): bool
    {
        $trace = ['provider' => $email->provider, 'provider_message_id' => $email->messageId];
        // Ochrana proti smyčce: e-mail od Báry (i jiné firmy) se do místnosti nevrací.
        if ($this->addresses->companyFor($email->from) !== null) {
            Log::warning('Příchozí e-mail z adresy parťáka se nepřijímá.', $trace);

            return true;
        }

        if ($email->body === '') {
            // TODO(#242): e-mail jen s fotkou bude zpráva s přílohou; prázdná by Báře spustila tah o ničem.
            Log::warning('Příchozí e-mail bez předmětu i textu se nepřijímá.', $trace);

            return true;
        }

        $companies = $this->companies($email);
        if ($companies === []) {
            Log::warning('Příchozí e-mail na adresu, která nepatří žádné firmě; poskytovatel ho zopakuje.', $trace);

            return false;
        }

        foreach ($companies as $companyId) {
            $this->deliver($companyId, $email, [...$trace, 'company_id' => $companyId]);
        }

        return true;
    }

    /** @return list<string> firmy, kterým e-mail patří, každá jednou */
    private function companies(InboundEmail $email): array
    {
        $companies = [];
        foreach ($email->recipients as $recipient) {
            // Otisk místo adresy: evidence doručení nenese osobní údaje.
            $delivery = hash('sha256', $email->messageId."\n".mb_strtolower(trim($recipient)));
            $companies[] = InboundDelivery::companyFor($email->provider, $delivery, $this->addresses->companyFor($recipient));
        }

        return array_values(array_unique(array_filter($companies, is_string(...))));
    }

    /** @param  array<string, string>  $trace */
    private function deliver(string $companyId, InboundEmail $email, array $trace): void
    {
        // Odchozí adresa ještě není adresa firmy ({@see EmailDriver::senderAddress()}), smyčku přes ni hlídá tohle.
        if (mb_strtolower((string) $this->driver->senderAddress($companyId)) === mb_strtolower($email->from)) {
            Log::warning('Příchozí e-mail z adresy parťáka se nepřijímá.', $trace);

            return;
        }
        $received = $this->inbox->receive($companyId, $email->toIncomingMessage());
        if ($received->rejected !== null) {
            // Opakování nepomůže a zákazníkova zpráva v místnosti není, proto `error`, ne varování.
            Log::error('Příchozí e-mail odmítnut příjmem zpráv.', [...$trace, 'code' => $received->rejected]);
        }
    }
}
