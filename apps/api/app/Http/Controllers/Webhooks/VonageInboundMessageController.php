<?php

namespace App\Http\Controllers\Webhooks;

use App\Domain\Sms\Drivers\Vonage\Inbound\VonageInbox;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final readonly class VonageInboundMessageController
{
    public function __construct(private VonageInbox $inbox) {}

    /**
     * Příchozí zpráva z Vonage Messages API.
     *
     * Volá jen Vonage s podepsaným webhookem, ne mobil. Přijatou, opakovanou i ignorovanou zprávu potvrdí 204;
     * na jinou odpověď Vonage posílá znovu. SMS na číslo, které nepatří žádné firmě, vrátí 503, ať ji Vonage zopakuje.
     */
    // V hlavičce `Authorization` nese podpis Vonage (JWT, `vonage.signed`), ne token mobilu; 401 je neplatný podpis,
    // proto operace v kontraktu nemá `security: []` (viz `BearerTokenSecurity`).
    public function __invoke(Request $request): Response
    {
        if (! $this->inbox->receive($request->json()->all())) {
            abort(503);
        }

        return response()->noContent();
    }
}
