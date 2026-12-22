<?php

namespace App\Domain\Email\Ses\Status;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\People\Actions\RecordIdentifierComplaint;
use App\Domain\People\Identifiers\IdentifierFingerprint;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\Rooms\Channels\Email\EmailChannel;
use App\Domain\Rooms\Outbound\Receipts\DeliveryReceipts;
use App\Domain\Rooms\Outbound\Receipts\ReceiptOutcome;
use Illuminate\Support\Facades\Log;

/**
 * Adaptér událostí e-mailu z Amazon SES (#1594, šev 1): událost převede na doručenku a předá ji
 * {@see DeliveryReceipts} stejně jako doručenku SMS (#1034), firmu bere ze štítku zprávy ({@see SesEvent::tags()}).
 * Stížnost (spam) zapíše ve firmě k adrese, ze které přišla ({@see RecordIdentifierComplaint}).
 * Do logu jdou jen ID zprávy u SES, typ události a ID firmy: adresa ani text ne.
 */
final readonly class SesStatusReceipts
{
    /** Kanál e-mailu určuje jméno kanálu doručenky i druh identifikátoru adresy příjemce. */
    public function __construct(
        private DeliveryReceipts $receipts,
        private Actions $actions,
        private IdentifierTypes $types,
        private EmailChannel $channel,
    ) {}

    /**
     * Přijme událost z ověřené zprávy SNS. `false` jen tehdy, když doručenka předběhla výsledek odeslání a SNS ji
     * má zopakovat. Jinak `true`, i když se nic nezměnilo: není to událost SES, zpráva bez štítků firmy a pokusu,
     * událost, která stav nemění, neznámá reference, opakovaná nebo opožděná událost.
     *
     * @param  array<mixed>  $payload  obsah zprávy SNS (`Message`) s ověřeným podpisem a tématem
     */
    public function receive(array $payload): bool
    {
        $event = SesEvent::fromPayload($payload);
        if ($event === null) {
            Log::warning('Zpráva SNS není událost SES; nic se nezapsalo.');

            return true;
        }
        $trace = ['ses_message_id' => $event->sesMessageId, 'event_type' => $event->type, 'company_id' => $event->companyId];
        if ($event->companyId === null) {
            // TODO(#490): systémový e-mail (kód při registraci, #210) štítek firmy nemá, takže varování zapíše i jeho běžné doručení.
            Log::warning('Událost SES bez štítku firmy; nic se nezměnilo.', $trace);

            return true;
        }
        if ($event->isComplaint()) {
            $this->complain($event->companyId, $event->complainedAddresses, $trace);

            return true;
        }
        $receipt = $event->receipt($this->channel->name());
        if ($receipt === null) {
            Log::info('Událost SES bez reference pokusu nebo taková, která stav nemění; nic se nezměnilo.', $trace);

            return true;
        }

        return $this->receipts->record($event->companyId, $receipt) !== ReceiptOutcome::Retry;
    }

    /**
     * Zapíše stížnost na každou adresu, i když ji mezitím ve firmě nikdo nemá (#244): e-mail jí firma poslala.
     *
     * @param  list<string>  $addresses
     * @param  array<string, string|null>  $trace
     */
    private function complain(string $companyId, array $addresses, array $trace): void
    {
        foreach ($addresses as $address) {
            try {
                $identifier = $this->types->identify($this->channel->senderIdentifierType(), $address);
            } catch (InvalidIdentifier) {
                Log::warning('Stížnost SES s neplatnou adresou; nic se nezměnilo.', $trace);

                continue;
            }
            $fingerprint = IdentifierFingerprint::of($companyId, $identifier->type, $identifier->value);
            $result = $this->actions->run(Actor::system($companyId), new RecordIdentifierComplaint($fingerprint), "complaint:{$fingerprint}");
            if (! $result->ok()) {
                Log::warning('Stížnost SES se nezapsala.', [...$trace, 'reason' => $result->reason]);
            }
        }
    }
}
