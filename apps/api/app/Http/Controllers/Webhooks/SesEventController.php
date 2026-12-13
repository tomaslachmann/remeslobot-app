<?php

namespace App\Http\Controllers\Webhooks;

use App\Domain\Email\Ses\Status\SesStatusReceipts;
use App\Http\Middleware\Webhooks\VerifySnsSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class SesEventController
{
    public function __construct(private SesStatusReceipts $receipts) {}

    /**
     * Událost e-mailu z Amazon SES přes Amazon SNS.
     *
     * Volá jen SNS s podepsanou zprávou tématu událostí SES, ne mobil. Potvrzení odběru tématu server potvrdí na adrese
     * SNS. Zapsanou, opakovanou, opožděnou i ignorovanou událost potvrdí 204; na jinou odpověď SNS posílá znovu.
     * Událost, která předběhla výsledek odeslání, a nepotvrzený odběr vrátí 503, ať je SNS zopakuje.
     */
    // Podpis nese tělo zprávy SNS (`VerifySnsSignature`), ne token mobilu; 401 je neplatný podpis nebo cizí téma.
    // SNS posílá JSON s `Content-Type: text/plain`, proto se tělo čte přímo.
    public function __invoke(Request $request): Response
    {
        /** @var array<string, mixed> $message ověřená zpráva SNS (`VerifySnsSignature`) */
        $message = json_decode($request->getContent(), true);
        $type = $message['Type'];
        if ($type === 'SubscriptionConfirmation' && ! self::confirm($message['SubscribeURL'] ?? null, $message['TopicArn'])) {
            abort(503);
        }
        if ($type !== 'Notification') {
            return response()->noContent();
        }
        $event = is_string($message['Message'] ?? null) ? json_decode($message['Message'], true) : null;
        if (! $this->receipts->receive(is_array($event) ? $event : [])) {
            abort(503);
        }

        return response()->noContent();
    }

    /** Potvrdí odběr tématu `$topicArn` na adrese SNS ze zprávy; adresa jinam se nevolá. */
    private static function confirm(mixed $url, mixed $topicArn): bool
    {
        if (! is_string($url) || ! is_string($topicArn) || ! VerifySnsSignature::isSubscribeUrl($url, $topicArn)) {
            Log::warning('Potvrzení odběru SNS s adresou mimo SNS; nic se nepotvrdilo.');

            return false;
        }
        try {
            VerifySnsSignature::client()->get($url)->throw();
        } catch (Throwable) {
            Log::warning('Odběr tématu SNS se nepotvrdil; SNS ho zopakuje.');

            return false;
        }
        Log::info('Odběr tématu událostí SES potvrzen.');

        return true;
    }
}
