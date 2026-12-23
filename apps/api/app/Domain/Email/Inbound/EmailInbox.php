<?php

namespace App\Domain\Email\Inbound;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\Inbound\Attachments\InboundAttachments;
use App\Domain\Rooms\Deliveries\InboundDelivery;
use App\Domain\Rooms\EmailThreads\RecordInboundEmail;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;

/**
 * Příjem e-mailu na adresu parťáka (#242, šev 1), stejnou cestou jako příchozí SMS (#241): najde firmu podle adresy, na
 * kterou e-mail přišel, a předá zprávu `Inbox`. Párování odesílatele, místnost, karanténa a tah jsou společné.
 *
 * E-mail na parťáky dvou firem dostane každá firma zvlášť. Firmu určí evidence doručení ({@see InboundDelivery}) pro
 * zprávu a adresu: opakovaný webhook jde do firmy, která zprávu dostala poprvé. Druhou zprávu pak zastaví unikát
 * `(company_id, provider, provider_message_id)` v `Inbox` (ADR 0038). Do logu nejdou adresy, předmět ani text.
 *
 * Po uložení zprávy se u ní zapíše vlákno e-mailu a počet jeho příloh ({@see RecordInboundEmail}), ať odpověď přijde do téhož vlákna, a její
 * přílohy ({@see InboundAttachments}); e-mail jen s přílohou je zpráva {@see InboundEmail::ATTACHMENT_ONLY}. Co zprávě po
 * prvním doručení chybí (spadlo, údržba úložiště), opakované doručení doplní: zápis vlákna i jednotlivé přílohy. Co už
 * zapsané je, opakování nepíše znovu.
 */
final readonly class EmailInbox
{
    public function __construct(
        private AssistantAddresses $addresses,
        private EmailDriver $driver,
        private Inbox $inbox,
        private InboundAttachments $attachments,
        private Actions $actions,
    ) {}

    /**
     * Přijme e-mail z ověřeného webhooku. `false` jen tehdy, když žádná adresa příjemce nepatří žádné firmě: nic se
     * nezapsalo a poskytovatel má doručení zopakovat, nebo když přílohy čekají na konec údržby úložiště. Jinak `true`,
     * i když se nic nezapsalo, protože opakování nepomůže (e-mail od parťáka, prázdný e-mail) nebo zpráva už v místnosti je.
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
            // Prázdná zpráva by Báře spustila tah o ničem; e-mail jen s přílohou prázdný není.
            Log::warning('Příchozí e-mail bez předmětu, textu i přílohy se nepřijímá.', $trace);

            return true;
        }

        $companies = $this->companies($email);
        if ($companies === []) {
            Log::warning('Příchozí e-mail na adresu, která nepatří žádné firmě; poskytovatel ho zopakuje.', $trace);

            return false;
        }

        $complete = true;
        foreach ($companies as $companyId) {
            $complete = $this->deliver($companyId, $email, [...$trace, 'company_id' => $companyId]) && $complete;
        }

        return $complete;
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

    /**
     * @param  array<string, string>  $trace
     * @return bool `false`, když má poskytovatel doručení zopakovat kvůli přílohám
     */
    private function deliver(string $companyId, InboundEmail $email, array $trace): bool
    {
        // Odchozí adresa ještě není adresa firmy ({@see EmailDriver::senderAddress()}), smyčku přes ni hlídá tohle.
        if (mb_strtolower((string) $this->driver->senderAddress($companyId)) === mb_strtolower($email->from)) {
            Log::warning('Příchozí e-mail z adresy parťáka se nepřijímá.', $trace);

            return true;
        }
        $received = $this->inbox->receive($companyId, $email->toIncomingMessage());
        if ($received->rejected !== null) {
            // Opakování nepomůže a zákazníkova zpráva v místnosti není, proto `error`, ne varování.
            Log::error('Příchozí e-mail odmítnut příjmem zpráv.', [...$trace, 'code' => $received->rejected]);
        }
        if ($received->messageId === null) {
            return true;
        }
        $message = CompanyContext::run($companyId, fn (): ?RoomMessage => RoomMessage::query()->whereKey($received->messageId)->first(['id', 'email_attachments', 'email_attachment_outcome']));
        // Co zpráva zapsané má, opakované doručení nepíše znovu; zápis ztracený pádem doplní.
        $attachments = count($email->attachments);
        if ($message?->email_attachments === null && ! $this->record($companyId, new RecordInboundEmail($received->messageId, $email->internetMessageId, $email->references, $email->subject, $attachments), $trace)) {
            // Odmítnutý zápis (člověk mezitím vymazaný) opakování nespraví a přílohy k takové zprávě nepatří.
            return true;
        }
        if ($email->attachments === [] || $message?->email_attachment_outcome !== null) {
            return true;
        }
        $outcome = $this->attachments->store($companyId, $received->messageId, $email, $trace);
        if ($outcome !== null) {
            // Vlákno a předmět už zpráva má; výsledek je nenese, ať zákazníkův text není ve vstupech příkazů dvakrát.
            $this->record($companyId, new RecordInboundEmail($received->messageId, null, '', '', $attachments, $outcome), $trace);
        }

        return $outcome !== null;
    }

    /**
     * @param  array<string, string>  $trace
     * @return bool `false`, když se zápis odmítl
     */
    private function record(string $companyId, RecordInboundEmail $record, array $trace): bool
    {
        $recorded = $this->actions->run(Actor::system($companyId), $record);
        if (! $recorded->ok()) {
            Log::error('Vlákno a přílohy příchozího e-mailu se u zprávy nezapsaly.', [...$trace, 'code' => $recorded->rejectionCode($recorded->outcome->value)]);
        }

        return $recorded->ok();
    }
}
