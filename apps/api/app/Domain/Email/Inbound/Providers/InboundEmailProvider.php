<?php

namespace App\Domain\Email\Inbound\Providers;

use App\Domain\Email\EmailServiceProvider;
use App\Domain\Email\Inbound\EmailInbox;
use App\Domain\Email\Inbound\InboundEmail;
use App\Support\Registry\Named;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Poskytovatel příchozího e-mailu (#242): modul v podsložce `Providers` registrovaný pod
 * {@see EmailServiceProvider::INBOUND_PROVIDERS}, vybírá se jménem v `email.inbound.provider`. Zná jen podpis a tvar svého
 * webhooku; firma, místnost a opakování jsou společné ({@see EmailInbox}).
 *
 * TODO(#242): modul Amazon SES (pravidlo příjmu → SNS, podpis jako `VerifySnsSignature`, rozbor MIME).
 */
interface InboundEmailProvider extends Named
{
    /**
     * Přijímá poskytovatel v tomto prostředí e-maily? Jen pak smí odchozí e-mail nést adresu parťáka jako `Reply-To`
     * (`AssistantAddresses::replyTo()`): odpověď na adresu, kterou nikdo nepřijímá, by se zákazníkovi vrátila.
     */
    public function receives(): bool;

    /** Je webhook opravdu od poskytovatele? Bez nastaveného tajemství vždy `false`. */
    public function verified(string $body, HeaderBag $headers): bool;

    /**
     * E-mail z těla ověřeného webhooku; `null`, když tělo příchozí e-mail není. Modul odstřihne jméno od adresy odesílatele
     * („Jan Novák <jan@…>“), jinak e-mail skončí v místnosti bez člověka, a předá verdikt o odesílateli a hlavičky automatů.
     */
    public function email(string $body): ?InboundEmail;
}
