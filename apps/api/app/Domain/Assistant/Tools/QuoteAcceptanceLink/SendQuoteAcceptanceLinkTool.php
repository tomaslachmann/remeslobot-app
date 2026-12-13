<?php

namespace App\Domain\Assistant\Tools\QuoteAcceptanceLink;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Customer\CustomerDelivery;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\TurnKey;
use App\Domain\Quotes\Messages\AcceptLink\QuoteAcceptLinkTemplate;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Zákazník zprávou napsal, že nabídku bere (`send_quote_acceptance_link`, #1962, story Nabídka #47; zakladatel 25. 11. 2026:
 * „Pošle odkaz na přijetí (Doporučeno)“): Bára poděkuje, pošle odkaz s tlačítkem „Přijímám“ a řekne, že přijetí se
 * potvrzuje tam ({@see QuoteAcceptLinkTemplate}); řemeslník dostane zprávu ({@see PendingNotice}). Nabídka se sama nepřijme:
 * přijme ji jen zákazník přes odkaz (`AcceptQuote`). Že ji zákazník bere, pozná model (ADR 0041), ne kód.
 *
 * Zakázku najde {@see QuoteToAccept} mezi otevřenými zakázkami zákazníka místnosti, `job_id` od modelu jen vybírá mezi
 * nimi. Odkaz je tentýž, který zákazník dostal se zprávou o nabídce ({@see QuoteSentMessage::sentLink()}): parťák na
 * straně zákazníka nový odkaz vydat nesmí (`IssuePortalLink` je „zákazník nikdy“). Zpráva je odpověď tahu místo
 * `reply_customer`: pošle ji režim ({@see CustomerDelivery}) pod klíčem z klíče volání a tah jí končí, jako šablonou
 * předání. Když odkaz poslat nejde (žádná, stažená, prošlá či přijatá nabídka, odkaz neodešel nebo neplatí, „mluvím jen
 * já“, odpověď v tahu už odešla), nic neodejde a model dostane pravdivý důvod a radu.
 *
 * Zprávu řemeslníkovi nástroj jen přiloží ({@see PendingNotice}); založí ji jádro tahu až po předání, když šablona
 * opravdu odešla (review #1964 S1): šablonu, kterou režim nepošle (zastavený tah, odmítnutí, odpověď už odešla),
 * řemeslník jako odcházející nečte. Když zákazník chce v téže zprávě i něco dalšího, odpoví Bára běžně přes
 * `reply_customer` a nástroj nevolá (zakladatel 12. 12. 2026); odkaz jako součást její odpovědi řeší TODO(#1965).
 *
 * Třída nástroje je zápis bez dopadu ven (`RaiseProposal`): zprávu řemeslníkovi zakládá jádro, odpověď zákazníkovi
 * posílá režim jako každou odpověď tahu. Navazující tah ho proto nemá. Schéma není strict: strict schémata režimu customer
 * jsou na stropu velikosti gramatiky; vstup ověří nástroj sám.
 */
final readonly class SendQuoteAcceptanceLinkTool implements TurnTool
{
    public const string NAME = 'send_quote_acceptance_link';

    /** TODO(#746): texty pro model bez evalu. */
    public const string DESCRIPTION = 'Zavolej, když zákazník zprávou napíše, že nabídku bere nebo přijímá (třeba „beru to“, „souhlasím s nabídkou“). '
        .'Zákazník místo tvé odpovědi dostane poděkování a odkaz, kde nabídku přijme tlačítkem „Přijímám“, a řemeslník zprávu, že ji zákazník bere. '
        .'Nabídka se tím sama nepřijme. Zpráva s odkazem je tvoje odpověď a tah jí končí: ostatní nástroje volej dřív, reply_customer už ne. '
        .'Když zákazník v téže zprávě chce i něco dalšího (třeba se ptá, kdy přijdete), odpověz mu běžně přes reply_customer a tenhle nástroj nevolej. '
        .'Když se zákazník na nabídku jen ptá nebo váhá, nevolej ho.';

    public const string JOB_ID = 'id zakázky z open_jobs, jejíž nabídku zákazník bere; null, když to z rozhovoru nevíš.';

    public const string SENT = 'Zákazník dostal poděkování a odkaz, kde nabídku přijme tlačítkem „Přijímám“, a řemeslník zprávu, že ji zákazník bere. '
        .'Přijatá je, až ji zákazník přijme v odkazu. Tah tím končí.';

    public const string NO_CUSTOMER = 'V místnosti není zákazník, ke kterému by nabídka patřila. Nic neodešlo.';

    public const string SILENT = 'S tímhle zákazníkem mluví jen řemeslník, odkaz mu neposílám. Nic neodešlo a nabídka přijatá není. '
        .'Předej řemeslníkovi přes ask_tradesman, že ji zákazník chce přijmout.';

    public const string NO_LINK = 'Odkaz na nabídku zákazník se zprávou o ní nedostal nebo už neplatí, takže ho poslat nejde. Nic neodešlo a nabídka přijatá není. '
        .'Předej řemeslníkovi přes ask_tradesman, že ji zákazník chce přijmout, a zákazníkovi řekni, že se ptáš.';

    public const string ALREADY_REPLIED = 'Odpověď zákazníkovi v tomhle tahu už odešla, odkaz mu proto neposílám. Nic neodešlo a nabídka přijatá není. '
        .'Předej řemeslníkovi přes ask_tradesman, že ji zákazník chce přijmout.';

    /** Zpráva řemeslníkovi; odkaz ani token v ní není. */
    public const string NOTICE = 'Zákazník napsal, že bere nabídku k zakázce „%s“. Odkaz, kde ji přijme tlačítkem „Přijímám“, mu odchází; přijatá zatím není.';

    public function __construct(private QuoteToAccept $quotes, private QuoteSentMessage $sent, private ReplyCustomerTool $reply, private CustomerOutbox $outbox) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $schema = StrictSchema::object(['job_id' => ['type' => ['string', 'null'], 'description' => self::JOB_ID]]);

        return new Tool(self::NAME, self::DESCRIPTION, json_encode($schema, StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::of($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer];
    }

    /**
     * Šablona s odkazem pro režim a zpráva řemeslníkovi po jejím odeslání, nebo proč nic neodešlo. Obnovený tah najde
     * tutéž zakázku a odkaz; zpráva řemeslníkovi i zákazníkovi jsou pod klíči z klíče volání, podruhé nevzniknou.
     * Odpověď tahu, která už odešla (třeba `reply_customer` ve stejné odpovědi modelu), odkaz zastaví; vlastní šablona
     * tohoto volání po obnově tahu ne.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        if ($this->reply->replied($run->turn) && ! $this->outbox->hasMessageIn($run->turn->companyId, [TurnKey::template($run->idempotencyKey)])) {
            return ToolOutcome::error(self::ALREADY_REPLIED);
        }
        $room = $run->turn->subjectId;
        $found = CompanyContext::run($run->turn->companyId, function () use ($call, $room): array|string {
            $customer = RoomCustomer::of($room);
            if ($customer === null) {
                return self::NO_CUSTOMER;
            }
            if (RoomCustomer::silent($room)) {
                return self::SILENT;
            }
            $quote = $this->quotes->of($customer, JobPerson::jobId($call));
            if (is_string($quote)) {
                return $quote;
            }
            $link = $this->link($quote['quote_ids'], $room);

            return $link === null ? self::NO_LINK : [$quote['job']['title'], $link];
        });
        if (is_string($found)) {
            return ToolOutcome::error($found);
        }
        [$title, $link] = $found;
        $notice = new PendingNotice(sprintf(self::NOTICE, $title), null, $run->turn->lastInputId);

        return new ToolOutcome(self::SENT, endsTurn: true, template: QuoteAcceptLinkTemplate::NAME, pendingNotice: $notice, templateLink: $link);
    }

    /**
     * Platný odkaz, který zákazník místnosti `$room` dostal se zprávou o některé z nabídek `$quoteIds` (od nejnovější).
     *
     * @param  list<string>  $quoteIds
     */
    private function link(array $quoteIds, string $room): ?MessageLinkRef
    {
        foreach ($quoteIds as $quoteId) {
            $link = $this->sent->sentLink($quoteId, $room);
            if ($link !== null) {
                return $link;
            }
        }

        return null;
    }
}
