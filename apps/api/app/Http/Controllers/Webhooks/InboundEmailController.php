<?php

namespace App\Http\Controllers\Webhooks;

use App\Domain\Email\Inbound\EmailInbox;
use App\Domain\Email\Inbound\Providers\InboundEmailProvider;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

final readonly class InboundEmailController
{
    public function __construct(private InboundEmailProvider $provider, private EmailInbox $inbox) {}

    /**
     * Příchozí e-mail na adresu parťáka.
     *
     * Volá jen poskytovatel e-mailu s ověřeným webhookem, ne mobil. Přijatý, opakovaný i ignorovaný e-mail potvrdí 204;
     * na jinou odpověď poskytovatel posílá znovu. E-mail na adresu, která nepatří žádné firmě, vrátí 503, ať ho
     * poskytovatel zopakuje.
     */
    // 401 je neověřený webhook (`VerifyInboundEmail`), ne token mobilu.
    public function __invoke(Request $request): Response
    {
        $email = $this->provider->email($request->getContent());
        if ($email === null) {
            Log::warning('Webhook není příchozí e-mail; nic se nezapsalo.', ['provider' => $this->provider->name()]);

            return response()->noContent();
        }
        if (! $this->inbox->receive($email)) {
            abort(503);
        }

        return response()->noContent();
    }
}
