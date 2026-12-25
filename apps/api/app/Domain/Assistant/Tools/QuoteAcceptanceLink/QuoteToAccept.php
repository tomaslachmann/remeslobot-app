<?php

namespace App\Domain\Assistant\Tools\QuoteAcceptanceLink;

use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;

/**
 * Kterou nabídku zákazník bere (#1962): mezi otevřenými zakázkami zákazníka místnosti ({@see CustomerJobs}) zakázka,
 * jejíž odeslaná nabídka čeká na přijetí (`SentQuotes::factsOfJob()`, stav pro zákazníka `sent`: ne přijatá, odmítnutá,
 * stažená ani po dni platnosti) a nečeká nad ní novější neodeslaná verze ({@see SentQuotes::withNewerVersion()}: starou
 * by zákazník stejně nepřijal). Že zákazník nabídku bere, pozná model (ADR 0041); kód jen najde, ke které zakázce to
 * jde pravdivě vztáhnout, a jinak řekne proč ne. Odkaz do portálu je odkaz zakázky, proto rozhoduje zakázka, ne nabídka:
 * víc čekajících nabídek téže zakázky je jedna zakázka. Odkaz najde {@see link()} pro nástroj `send_quote_acceptance_link`
 * i pro tvrzení odpovědi `quote_acceptance_link` (#1965). Čte ve firmě z kontextu volajícího.
 */
final readonly class QuoteToAccept
{
    /** TODO(#746): texty pro model bez evalu. */
    public const string NONE = 'Zákazník nemá žádnou odeslanou nabídku, kterou by šlo přijmout. Nic neodešlo. Neříkej, že nabídku přijal; '
        .'když nevíš, co bere, zeptej se ho, jinak to předej řemeslníkovi přes ask_tradesman.';

    public const string NOT_AWAITING = 'Žádná nabídka zákazníka teď na přijetí nečeká (%s). Nic neodešlo a nic se nepřijalo. '
        .'Když je nabídka už přijatá, řekni mu to; jinak to předej řemeslníkovi přes ask_tradesman a zákazníkovi řekni, že se ptáš.';

    public const string MANY = 'Na přijetí čekají nabídky u víc zakázek: %s. Nic neodešlo. Zavolej znovu s job_id té, kterou zákazník bere; '
        .'když to z rozhovoru nepoznáš, zeptej se ho.';

    public const string NOT_OPEN = CustomerJobs::NOT_OPEN.' Nic neodešlo. Zavolej znovu s job_id z open_jobs, nebo bez něj.';

    public const string NO_LINK = 'Odkaz na nabídku zákazník se zprávou o ní nedostal nebo už neplatí, takže ho poslat nejde. Nic neodešlo a nabídka přijatá není. '
        .'Předej řemeslníkovi přes ask_tradesman, že ji zákazník chce přijmout, a zákazníkovi řekni, že se ptáš.';

    /** Nad odeslanou verzí čeká novější; není to stav nabídky, jen důvod pro model. */
    private const string UPDATING = 'updating';

    /** Jak se stav nabídky, která na přijetí nečeká, řekne modelu. */
    private const array STATES = [
        Quote::ACCEPTED => 'už přijatá',
        Quote::DECLINED => 'odmítnutá',
        Quote::WITHDRAWN => 'stažená řemeslníkem',
        Quote::EXPIRED => 'po platnosti',
        Quote::LAPSED => 'po platnosti',
        self::UPDATING => 'řemeslník ji upravuje a novou verzi ještě neposlal',
    ];

    /** Stav, který {@see self::STATES} nezná (nově přidaný): modelu ne surově, jen že nečeká (review #1964 L3). */
    private const string OTHER_STATE = 'nečeká na přijetí';

    public function __construct(private CustomerJobs $jobs, private QuoteSentMessage $sent) {}

    /**
     * Zakázka ({@see of()}) a platný odkaz, který zákazník místnosti `$roomId` dostal se zprávou o některé z jejích čekajících
     * nabídek, od nejnovější ({@see QuoteSentMessage::sentLink()}); jinak text pro model, proč odkaz poslat nejde. `$many`
     * je rada u nabídek víc zakázek ({@see of()}).
     *
     * @return array{job: array{id: string, title: string}, link: MessageLinkRef}|string
     */
    public function link(string $personId, string $roomId, ?string $jobId, string $many = self::MANY): array|string
    {
        $quote = $this->of($personId, $jobId, $many);
        if (is_string($quote)) {
            return $quote;
        }
        foreach ($quote['quote_ids'] as $quoteId) {
            $link = $this->sent->sentLink($quoteId, $roomId);
            if ($link !== null) {
                return ['job' => $quote['job'], 'link' => $link];
            }
        }

        return self::NO_LINK;
    }

    /**
     * Zakázka zákazníka `$personId` (jen `$jobId`, když ho model poslal) s nabídkami, které čekají na přijetí, od
     * nejnovější; jinak text pro model, proč odkaz poslat nejde. U nabídek víc zakázek rada `$many` (formát se `%s` pro
     * zakázky): nástroj umí zakázku vybrat `job_id`, tvrzení odpovědi ne (#1965).
     *
     * @return array{job: array{id: string, title: string}, quote_ids: list<string>}|string
     */
    public function of(string $personId, ?string $jobId, string $many = self::MANY): array|string
    {
        $jobs = $this->jobs->open($personId);
        if ($jobId !== null) {
            $jobs = array_values(array_filter($jobs, fn (array $job): bool => $job['id'] === strtolower($jobId)));
            if ($jobs === []) {
                return self::NOT_OPEN;
            }
        }
        $today = Company::current()->today();
        [$awaiting, $others] = [[], []];
        foreach ($jobs as $job) {
            $quotes = SentQuotes::factsOfJob($job['id'], $today);
            $newer = SentQuotes::withNewerVersion(array_column($quotes, 'id'));
            $quotes = array_map(fn (array $quote): array => $quote['state'] === Quote::SENT && in_array($quote['id'], $newer, true) ? [...$quote, 'state' => self::UPDATING] : $quote, $quotes);
            $waiting = array_values(array_filter($quotes, fn (array $quote): bool => $quote['state'] === Quote::SENT));
            if ($waiting !== []) {
                $awaiting[] = ['job' => ['id' => $job['id'], 'title' => $job['title']], 'quote_ids' => array_reverse(array_column($waiting, 'id'))];
            }
            foreach ($quotes as $quote) {
                $others[] = sprintf('zakázka „%s“: %s', $job['title'], self::STATES[$quote['state']] ?? self::OTHER_STATE);
            }
        }

        return match (true) {
            count($awaiting) === 1 => $awaiting[0],
            count($awaiting) > 1 => sprintf($many, implode(', ', array_map(fn (array $found): string => "„{$found['job']['title']}“ (job_id {$found['job']['id']})", $awaiting))),
            $others === [] => self::NONE,
            default => sprintf(self::NOT_AWAITING, implode(', ', $others)),
        };
    }
}
