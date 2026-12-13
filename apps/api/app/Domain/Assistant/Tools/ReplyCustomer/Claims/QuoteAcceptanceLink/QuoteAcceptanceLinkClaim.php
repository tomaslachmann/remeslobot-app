<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\QuoteAcceptanceLink;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\QuoteAcceptanceLink\QuoteToAccept;
use App\Domain\Assistant\Tools\QuoteAcceptanceLink\SendQuoteAcceptanceLinkTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CarriesLink;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\RoomCustomer;
use WeakMap;

/**
 * Tvrzení `quote_acceptance_link` (#1965, story Nabídka #47; zakladatel 12. 12. 2026: „Odkaz v odpovědi Báry (Doporučeno)“,
 * Bára odpoví vlastními slovy na vše a odkaz na přijetí bude součástí její odpovědi, kód ho ověří a doplní): zákazník
 * napsal, že nabídku bere, a v téže zprávě chce i něco dalšího. Za `{claim:n}` doplní kód zástupné místo odkazu do portálu
 * a odpověď ponese týž odkaz, který zákazník dostal se zprávou o nabídce; adresu složí až odeslání kanálem. Zakázku
 * a odkaz najde {@see QuoteToAccept::link()} stejně jako nástroj `send_quote_acceptance_link`. Nabídka se sama nepřijme.
 *
 * Tvrzení nemá `job_id`, jen druh: rozpočet strict schémat režimu customer (stejná velikost jako dřív, `agreement` se kvůli
 * tomu přesunulo do společné větve) další pole nepustí. Zakázku najde kód, když nabídka čeká jen u jedné; u víc zakázek
 * Bára dostane vlastní radu {@see MANY}: odpovědět bez odkazu, doptat se a odkaz poslat nástrojem s `job_id` až potom
 * (pravidlo jedné zprávy na tah, okraj #1965).
 *
 * Oporu nedá nabídka, která na přijetí nečeká, ani odkaz, který neodešel nebo neplatí: Bára dostane tutéž radu jako od
 * nástroje a další pokus. Režim „mluvím jen já“ oporu nebere: odpověď v něm jde vždy na kartu a schválenou odpověď
 * řemeslník posílá sám (review #1971 L1). Řemeslník se o „beru to“ dozví jako u nástroje ({@see notice()}). Třída rizika
 * jako nástroj: odkaz je ten, který řemeslník už poslal, odpověď s ním odejde sama.
 */
final readonly class QuoteAcceptanceLinkClaim implements CarriesLink, Free, GuidesRetry
{
    public const string NAME = 'quote_acceptance_link';

    /** TODO(#746): text pro model bez evalu. */
    public const string DESCRIPTION = 'Dej, když zákazník napíše, že nabídku bere, a v téže zprávě chce i něco dalšího. '
        .'Do textu dej {claim:n}: doplní se odkaz, kde zákazník nabídku přijme tlačítkem „Přijímám“, třeba „Nabídku přijmete tlačítkem „Přijímám“ tady: {claim:1}“. Adresu odkazu nepiš. Nabídka se tím sama nepřijme.';

    /** Co tvrzení dokládá, pro kontrolní volání. */
    public const string SUPPORT = 'odkaz, kde zákazník nabídku přijme tlačítkem „Přijímám“; přijatá zatím není';

    /** TODO(#746): text pro model bez evalu. Rada u nabídek víc zakázek; `%s` jsou zakázky s `job_id`. */
    public const string MANY = 'Na přijetí čekají nabídky u víc zakázek: %s. Nic neodešlo. Tvrzení quote_acceptance_link zakázku vybrat neumí '
        .'a nástroj send_quote_acceptance_link pošle jen poděkování s odkazem, bez odpovědi na zbytek zprávy. Odpověz proto přes '
        .'reply_customer bez tohoto tvrzení na ostatní, co zákazník chce, a zeptej se ho, kterou nabídku bere. Odkaz mu pošli '
        .'nástrojem send_quote_acceptance_link s job_id, až to napíše.';

    /** @var WeakMap<ScriptContent, array{job: array{id: string, title: string}, link: MessageLinkRef}|string> nalezené pro scénář */
    private WeakMap $found;

    public function __construct(private QuoteToAccept $quotes, private MessageLinks $links)
    {
        $this->found = new WeakMap;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME], 'description' => self::DESCRIPTION],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $found = $this->found($script);

        return is_array($found) ? ['job' => $found['job']['title'], 'link' => self::SUPPORT] : null;
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $link = $this->link($claim, $script);

        return $link === null ? null : $this->links->get($link->kind)->placeholder();
    }

    public function link(array $claim, ScriptContent $script): ?MessageLinkRef
    {
        $found = $this->found($script);

        return is_array($found) ? $found['link'] : null;
    }

    public function notice(array $claim, ScriptContent $script): string
    {
        $found = $this->found($script);

        return sprintf(SendQuoteAcceptanceLinkTool::NOTICE, is_array($found) ? $found['job']['title'] : '');
    }

    public function retryAdvice(array $claim, ScriptContent $script): string
    {
        $found = $this->found($script);

        return is_string($found) ? $found : QuoteToAccept::NO_LINK;
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Bez opory nikdy nekončí: rada {@see retryAdvice()} má přednost. */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }

    /**
     * Zakázka a odkaz pro zákazníka scénáře a jeho místnost, nebo text pro model, proč odkaz poslat nejde. Čte ve firmě
     * z kontextu volajícího jednou na scénář: oporu, frázi, odkaz i zprávu řemeslníkovi skládá týž scénář (review #1971 L3).
     *
     * @return array{job: array{id: string, title: string}, link: MessageLinkRef}|string
     */
    private function found(ScriptContent $script): array|string
    {
        if (! isset($this->found[$script])) {
            $room = $script->personId === null ? null : RoomCustomer::roomIdOfPerson($script->personId);
            $this->found[$script] = $script->personId === null || $room === null
                ? SendQuoteAcceptanceLinkTool::NO_CUSTOMER
                : $this->quotes->link($script->personId, $room, null, self::MANY);
        }

        return $this->found[$script];
    }
}
