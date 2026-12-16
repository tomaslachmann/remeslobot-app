<?php

namespace App\Domain\Quotes\Messages\Sent;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;

/**
 * „Posílám nabídku“ s odkazem do portálu (#1530, story Nabídka #47): platnost z tvrzení {@see QuoteMessageClaim}
 * a odkaz do portálu ({@see PortalMessageLink}), kde je nabídka s tlačítkem „Přijímám“.
 * Částka je v textu stejně jako u faktury, aby šly dvě nabídky od sebe poznat (#1994, rozhodnutí zakladatele 13. 12. 2026).
 * Název zakázky z tvrzení (#2004): odchází jen schválený řemeslníkem (`ApprovedJobTitle`), na kartě je z náhledu
 * (`ProposedJobTitle`); v uvozovkách, ať se nemusí skloňovat.
 * Text nese jen zástupné místo odkazu; adresu s tokenem dosadí až odeslání (dodatek ADR 0047). Posílá ji jen
 * souhlas s kartou „Poslat nabídku?“ ({@see QuoteSentMessage} přes {@see PortalMessages}, tutéž cestu jako faktura).
 * Platí do konce posledního dne platnosti nabídky: zpráva podržená přes noc po něm neodejde ({@see self::validUntil()}).
 * Text schvaluje zakladatel před sloučením.
 */
final readonly class QuoteSentTemplate extends MessageTemplate
{
    public const string NAME = 'quote_sent';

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

    /** Nic nového neslibuje a myšlení ji neposílá: odejde jen na souhlas s kartou. */
    public function area(): ?string
    {
        return null;
    }

    /**
     * Je o penězích (cena nabídky): téma pro dohodu „nikdy nezahajuj“ (#260), jako faktura. Zprávu na souhlas
     * řemeslníka dohoda nedrží (původ `tradesman`), téma ale má každá šablona.
     *
     * @return class-string<TemplateArea>
     */
    public function topic(): string
    {
        return MoneyArea::class;
    }

    /** Řemeslník ji schválil sám, takže smí i do „mluvím jen já“. */
    public function allowedWhenSilent(): bool
    {
        return true;
    }

    /**
     * Zpráva slibuje, že nabídku jde v portálu přijmout: po konci posledního dne platnosti (v pásmu firmy) se stáhne,
     * i když čekala na ráno (`past_valid_until`), jako připomínka termínu po lhůtě.
     */
    public function validUntil(TemplateClaims $claims): ?CarbonImmutable
    {
        return $claims->get(QuoteMessageClaim::class)->expiresAt;
    }

    /** Schválený název zakázky nese i řádek zprávy, ať ho předmět e-mailu vezme z téže zprávy (#2007). */
    public function recorded(TemplateClaims $claims): array
    {
        return $claims->get(QuoteMessageClaim::class)->recorded();
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        $claim = $claims->get(QuoteMessageClaim::class);
        $until = $claim->validUntil;
        $url = PortalMessageLink::PLACEHOLDER;
        $job = $claim->jobTitle === null ? '' : " k zakázce „{$claim->jobTitle->text}“";
        $quote = 'nabídku'.$job.($claim->payable === null || $claim->tax === null ? '' : ' na '.SpokenAmount::of($claim->payable).$claim->tax->value);
        $sent = $until === null ? "Posílám vám {$quote}." : "Posílám vám {$quote}, platí do ".SpokenTime::date(LocalDate::fromString($until->format('Y-m-d'))).'.';

        return "{$sent} Najdete ji tady a můžete ji tam rovnou přijmout: {$url}";
    }
}
