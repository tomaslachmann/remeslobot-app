<?php

namespace App\Http\Controllers\Webhooks;

use App\Domain\Sms\Drivers\Vonage\Status\VonageStatusReceipts;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final readonly class VonageMessageStatusController
{
    public function __construct(private VonageStatusReceipts $receipts) {}

    /**
     * Stav odeslané zprávy (doručenka) z Vonage Messages API.
     *
     * Volá jen Vonage s podepsaným webhookem, ne mobil. Zapsanou, opakovanou, opožděnou i ignorovanou doručenku
     * potvrdí 204; na jinou odpověď Vonage posílá znovu. Doručenka, která předběhla výsledek odeslání, vrátí 503,
     * ať ji Vonage zopakuje.
     */
    // V hlavičce `Authorization` nese podpis Vonage (JWT, `vonage.signed`), ne token mobilu; 401 je neplatný podpis,
    // proto operace v kontraktu nemá `security: []` (viz `BearerTokenSecurity`).
    public function __invoke(Request $request): Response
    {
        if (! $this->receipts->receive($request->json()->all())) {
            abort(503);
        }

        return response()->noContent();
    }
}
