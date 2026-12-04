<?php

namespace App\Domain\Sms\Drivers\Vonage\Status;

use App\Domain\Company\Numbers\AssistantNumbers;
use App\Domain\Rooms\Outbound\Receipts\DeliveryReceipts;
use App\Domain\Rooms\Outbound\Receipts\ReceiptOutcome;
use App\Domain\Sms\Drivers\Vonage\Usage\VonageReceiptUsage;
use App\Domain\Sms\Usage\SmsUsages;
use Illuminate\Support\Facades\Log;

/**
 * Adaptér doručenek SMS z Vonage (#1034, šev 1): webhook stavu převede na doručenku, firmu najde podle
 * čísla odesílatele (číslo parťáka, ze kterého SMS odešla) a doručenku předá {@see DeliveryReceipts}.
 * Doručenka spárovaná se zprávou firmy zapíše i počet částí a cenu k pokusu ({@see SmsUsages}, #1035);
 * cizí ani neznámá reference měření nezapíše.
 * Do logu jdou jen ID zprávy u Vonage, stav a číselný kód chyby: číslo příjemce ani text ne.
 */
final readonly class VonageStatusReceipts
{
    public function __construct(
        private AssistantNumbers $numbers,
        private DeliveryReceipts $receipts,
        private SmsUsages $usages,
    ) {}

    /**
     * Přijme webhook stavu. `false` jen tehdy, když doručenka předběhla výsledek odeslání a Vonage ji má
     * zopakovat. Jinak `true`, i když se nic nezměnilo: tělo není stav SMS, SMS bez reference pokusu
     * (kód k přihlášení), odesílatel není číslo parťáka, neznámá reference, opakovaná nebo opožděná doručenka.
     *
     * @param  array<mixed>  $payload  tělo webhooku s ověřeným podpisem
     */
    public function receive(array $payload): bool
    {
        $status = VonageMessageStatus::fromPayload($payload);
        if ($status === null) {
            Log::warning('Webhook Vonage není stav SMS; nic se nezapsalo.', ['channel' => is_string($payload['channel'] ?? null) ? $payload['channel'] : null]);

            return true;
        }
        $trace = ['message_uuid' => $status->messageUuid, 'status' => $status->status, 'error_code' => $status->errorCode];
        $receipt = $status->receipt();
        if ($receipt === null) {
            Log::info('Stav SMS bez reference pokusu nebo se stavem, který se nezapisuje; nic se nezměnilo.', $trace);

            return true;
        }
        $companyId = $this->numbers->companyFor($status->from);
        if ($companyId === null) {
            Log::warning('Stav SMS z čísla, které není číslem parťáka; nic se nezměnilo.', $trace);

            return true;
        }
        if ($status->errorCode !== null) {
            Log::info('Vonage hlásí nedoručení SMS.', [...$trace, 'company_id' => $companyId]);
        }

        $outcome = $this->receipts->record($companyId, $receipt);
        if ($outcome === ReceiptOutcome::Matched) {
            $this->usages->recordReceipt($companyId, $receipt->reference, VonageReceiptUsage::fromPayload($payload));
        }

        return $outcome !== ReceiptOutcome::Retry;
    }
}
