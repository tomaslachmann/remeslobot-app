<?php

namespace App\Domain\Quotes\Messages\FollowUp;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use Carbon\CarbonImmutable;

/**
 * Připomenutí odeslané nabídky, na kterou zákazník nereagoval (urgence, #56, story Nabídka #47 UC-6): pevný text z kódu,
 * částka a platnost poslední odeslané verze z tvrzení {@see QuoteMessageClaim} a tentýž odkaz do portálu i schválený
 * název zakázky, které zákazník dostal se zprávou o nabídce ({@see QuoteSentTemplate}; bez názvu ho neříká); text nese
 * jen zástupné místo odkazu, adresu dosadí až odeslání.
 * Model text nepíše ani nevidí, proto neprochází kontrolním voláním. Jestli a kdy připomenout, rozhoduje myšlení
 * (Hlídač je Bára, ADR 0044), ne lhůta v kódu; posílá ji `send_customer_template` jako zprávu zahájenou parťákem.
 */
final readonly class QuoteFollowUpTemplate extends MessageTemplate
{
    public const string NAME = 'quote_follow_up';

    public function name(): string
    {
        return self::NAME;
    }

    public function requires(): array
    {
        return [QuoteMessageClaim::class];
    }

    public function link(): string
    {
        return PortalMessageLink::NAME;
    }

    /**
     * Neutrální: připomíná, co zákazník už dostal, a nic nového neslibuje (zakladatel 5. 11. 2026: „Neutrální šablony
     * sama (Recommended)“). Zakázat ji jde dohodou „nikdy nezahajuj“ o penězích ({@see topic()}).
     */
    public function area(): ?string
    {
        return null;
    }

    /**
     * Je o nabídce, tedy o penězích, jako zpráva o odeslané nabídce (#260).
     *
     * @return class-string<TemplateArea>
     */
    public function topic(): string
    {
        return MoneyArea::class;
    }

    /** Po konci posledního dne platnosti už nabídku přijmout nejde: zpráva podržená přes noc pak neodejde. */
    public function validUntil(TemplateClaims $claims): ?CarbonImmutable
    {
        return $claims->get(QuoteMessageClaim::class)->expiresAt;
    }

    /** Schválený název zakázky nese i řádek zprávy, ať ho předmět e-mailu vezme z téže zprávy (#2007), jako `quote_sent`. */
    public function recorded(TemplateClaims $claims): array
    {
        return $claims->get(QuoteMessageClaim::class)->recorded();
    }

    public function noticeLabel(): string
    {
        return 'připomenutí nabídky';
    }

    /** Znění smí firma nahradit vlastním (tykání, #56); pozdrav a oznámení AI přidá až převzetí k odeslání (#720). */
    public function pattern(): string
    {
        return 'Připomínám {quote}{validity}. Když k ní máte otázky, napište mi. Najdete ji tady a můžete ji tam rovnou přijmout: {link}';
    }

    /** `validity` je celá vedlejší věta i s čárkou („, která platí do 5. ledna“), u nabídky bez platnosti prázdná. */
    public function slots(TemplateClaims $claims, AssistantPersona $persona): array
    {
        $claim = $claims->get(QuoteMessageClaim::class);
        $until = $claim->spokenUntil();

        return ['quote' => $claim->spokenQuote(), 'validity' => $until === null ? '' : ", která platí do {$until}", 'link' => PortalMessageLink::PLACEHOLDER];
    }

    public function samples(): array
    {
        return ['quote' => 'nabídku na 12 500 Kč', 'validity' => ', která platí do 31. března', 'link' => PortalMessageLink::PLACEHOLDER];
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        return self::fill($this->pattern(), $this->slots($claims, $persona));
    }
}
