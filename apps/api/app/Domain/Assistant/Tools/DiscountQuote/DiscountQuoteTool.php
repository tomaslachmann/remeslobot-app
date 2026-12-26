<?php

namespace App\Domain\Assistant\Tools\DiscountQuote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\DraftQuote\DraftQuoteTool;
use App\Domain\Assistant\Tools\DraftQuote\QuoteJob;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ProposeInvoice\ReplacedLines;
use App\Domain\Assistant\Tools\QuoteCards\QuoteCards;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Totals\ComputedTotals;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Totals\SpokenPercent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\QuoteDiscounts\DiscountSendCard;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Discount\DiscountedTotals;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Database\Transaction;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Sleva z celé nabídky řečená větou `discount_quote` (story #47, #1819; zakladatel 25. 12. 2026: „Připravit novou verzi
 * a nabídnout k odeslání (Doporučeno)“): „dej mu deset procent“ udělá totéž co ťuknutí na volbu slevy. Model pošle nabídku,
 * procento a slova řemeslníka; ceny položek sníží kód ({@see DiscountedTotals::content()}), zapíše novou verzi
 * ({@see EditQuote}) a založí kartu „Poslat nabídku?“ ({@see DiscountSendCard}). Čekající otázku zákazníka na slevu tím
 * vyřídí ({@see AskedDiscount}). Vše je jeden celek: když jedna část neprojde, nezapíše se nic a Bára dostane důvod.
 *
 * Z čeho se sleva počítá, má jedno pravidlo ({@see self::bases()}): slevy se nesčítají, nová sleva nahrazuje slevu, která
 * ještě neodešla. Kdykoli jsou ceny, ze kterých ji jde počítat, dvě a řemeslník neřekl kterou, kód nic nezapíše, řekne
 * částku z každé a vybere on (`from`; zakladatel 26. 12. 2026: „Zeptat se znovu“).
 *
 * Zákazníkovi nic neodchází. Slevu v korunách ani na jednu položku nástroj neumí. Jen režim řemeslníka.
 */
final readonly class DiscountQuoteTool implements TurnTool
{
    public const string NAME = 'discount_quote';

    /** Ceny, které zákazník dostal, před slevou v nich. */
    public const string FROM_ORIGINAL = 'original';

    /** Ceny, které zákazník má teď. */
    public const string FROM_SENT = 'sent';

    /** Ceny z novější verze, kterou zákazník ještě nedostal. */
    public const string FROM_UNSENT = 'unsent';

    /** TODO(#746): texty pro model v tomhle nástroji jsou bez evalu. */
    private const string DESCRIPTION = 'Zavolej, když ti řemeslník řekne, kolik procent slevy dát z celé nabídky („dej mu deset procent“), ať už sám od sebe, nebo jako odpověď zákazníkovi, který se na slevu ptal. '
        .'Připraví novou verzi nabídky se slevou a zeptá se ho, jestli ji poslat; send_quote pak nevolej. Zákazníkovi hned nic neodejde. '
        .'Když se zákazník na slevu ptal a čeká to mezi open_proposals, vyřídí se tím i to: close_handoff, answer_card ani write_customer kvůli slevě nevolej, zákazník se ji dozví z nabídky. '
        .'Nová sleva nahradí slevu, která zákazníkovi ještě neodešla („ne, radši patnáct“ → 15). Když chce k takové slevě ještě přidat, zeptej se, kolik procent to má být celkem. '
        .'Když má zákazník víc nabídek a z rozhovoru není jasné, ze které sleva má být, zeptej se. Když řekl slevu v korunách, zeptej se, kolik to má být procent. '
        .'Když chce slevu jen na některou položku, zeptej se na její novou cenu a uprav nabídku přes draft_quote. Procenta ani částky sama nepočítej.';

    private const string QUOTE_DESCRIPTION = 'ID nabídky (nebo adresa quotes/…) z open_proposals, z rozhovoru nebo z výsledku hledání.';

    private const string PERCENT_DESCRIPTION = 'Kolik procent slevy řekl, jako číslo: deset procent → 10, sedm a půl procenta → 7.5.';

    private const string SAID_DESCRIPTION = 'Jeho slova o slevě, doslova z jeho zprávy, jak je napsal, nic nepřidávej.';

    private const string FROM_DESCRIPTION = 'null; vyplň, až když ti nástroj vrátil víc cen, ze kterých jde slevu počítat, a řemeslník si vybral: original, sent, nebo unsent podle té nabídky.';

    /** Procento, částka před slevou a po ní. */
    public const string READY = 'Nová verze nabídky se slevou %s je připravená: místo %s teď %s. Zákazníkovi ještě neodešla.';

    /** Totéž u nabídky, o jejíž částce nejde říct pravdivou větu ({@see QuoteRevision::spokenPayable()}). */
    public const string READY_UNPRICED = 'Nová verze nabídky se slevou %s je připravená. Zákazníkovi ještě neodešla.';

    /** Jen když karta opravdu nese odpověď na otázku zákazníka. */
    public const string ANSWERED = ' Otázka zákazníka na slevu je tím vyřízená, slevu se dozví z nabídky, až odejde.';

    private const string FAILED = 'Nabídku se slevou nejde připravit';

    public const string NOT_WRITTEN = 'Sleva se do nabídky nezapsala: ';

    public const string NO_QUOTE = self::NOT_WRITTEN.'nabídku s tímhle quote_id ve firmě nenajdu. Najdi ji mezi záznamy.';

    public const string NO_PERCENT = self::NOT_WRITTEN.'sleva je číslo od 0.01 do 100, nejvýš se dvěma desetinnými místy. Když nevíš, kolik procent řemeslník myslel, zeptej se ho.';

    public const string WHICH = self::NOT_WRITTEN.'jde počítat z víc cen a vybrat musí řemeslník. Řekni mu výsledné částky, zeptej se, kterou myslel, a pak to pošli znovu s from.%s';

    /** Základ slevy a částka před slevou a po ní, podle `from`. */
    public const array BASES = [
        self::FROM_ORIGINAL => ' original: z ceny před slevou, kterou zákazník už dostal (%s), vyjde %s.',
        self::FROM_SENT => ' sent: z ceny, kterou má zákazník teď (%s), vyjde %s.',
        self::FROM_UNSENT => ' unsent: z novější verze, kterou zákazník ještě nedostal (%s), vyjde %s.',
    ];

    public const string EDITS_LOST = ' Úpravy v té novější verzi zůstanou jen s unsent, jinak zmizí; řekni mu to.';

    /** Položky neodeslané verze, které ve vybrané ceně nejsou. */
    public const string LOST_LINES = ' Položky, které byly jen v novější neodeslané verzi, v nabídce nezůstaly: %s. Řekni to řemeslníkovi a zeptej se, jestli je má mít i tahle.';

    /** Částka, o které nejde říct pravdivou větu. */
    private const string UNPRICED = 'částku neznám';

    /** Co Bára doplní, než nabídka se slevou půjde poslat, podle kódu odmítnutí karty; sleva se pak počítá z doplněné verze. */
    public const array HINTS = [
        'quote_incomplete' => ' Zeptej se řemeslníka na sazbu DPH u položek s odhadem a doplň ji přes draft_quote (quote_id, všechny položky, u těchto vat_code). Pak zavolej znovu discount_quote.',
        'quote_validity_lapsed' => ' Zeptej se řemeslníka, na jak dlouho má nabídka platit, a zapiš to přes draft_quote (quote_id, všechny položky a valid_days). Pak zavolej znovu discount_quote.',
    ];

    public function __construct(private Actions $actions, private DiscountSendCard $card, private AskedDiscount $asked, private HisWordsInTurn $words, private QuoteCards $quoteCards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'quote_id' => ['type' => 'string', 'description' => self::QUOTE_DESCRIPTION],
                'discount_percent' => ['type' => 'number', 'description' => self::PERCENT_DESCRIPTION],
                'said' => ['type' => 'string', 'minLength' => HisWordsInTurn::MIN_LENGTH, 'description' => self::SAID_DESCRIPTION],
                'from' => ['type' => ['string', 'null'], 'enum' => [self::FROM_ORIGINAL, self::FROM_SENT, self::FROM_UNSENT, null], 'description' => self::FROM_DESCRIPTION],
            ],
            'required' => ['quote_id', 'discount_percent', 'said', 'from'],
        ], StrictSchema::JSON_FLAGS));
    }

    /** Zapisuje verzi nabídky za řemeslníka; odešle ji až příkaz karty po jeho souhlasu. */
    public function riskType(): string
    {
        return EditQuote::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return QuoteJob::customerOf(QuoteJob::quoteIdOf($call), $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        // Obnovený tah: karta je poslední krok celku, takže když vznikla, je zapsané všechno.
        $done = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);
        if ($done !== null) {
            return self::ready($done, $run, $call);
        }
        $said = is_string($call->input['said'] ?? null) ? trim($call->input['said']) : '';
        $heard = $this->words->heard($run, $said);
        if ($heard === null) {
            return ToolOutcome::error(HisWordsInTurn::NOT_HIS_WORDS);
        }
        $prepared = CompanyContext::run($run->turn->companyId, fn (): array|ToolOutcome => self::prepare($call));
        if ($prepared instanceof ToolOutcome) {
            return $prepared;
        }
        [$quote, $content, $lost] = $prepared;
        try {
            $raised = $this->write($call, $run, $quote, $content, $said, $heard);
        } catch (Rejection $rejection) {
            return ToolOutcome::error($rejection->getMessage().(self::HINTS[$rejection->reasonCode] ?? ''));
        }
        // Čekající stažení starší verze nová verze předběhla, stejně jako u draft_quote; kartu k odeslání vyměnilo už založení.
        $stale = $this->quoteCards->withdrawStale($run, $quote->id, $quote->version + 1, DraftQuoteTool::STALE_CARDS);

        return self::ready($raised, $run, $call, $lost.$stale);
    }

    /**
     * Nabídka, obsah její nové verze se slevou a věta o položkách, které tím zmizí, nebo rada modelu. Čte ve firmě tahu.
     *
     * @return array{0: Quote, 1: QuoteContent, 2: string}|ToolOutcome
     */
    private static function prepare(ToolCall $call): array|ToolOutcome
    {
        $id = QuoteJob::quoteIdOf($call);
        $quote = $id === null ? null : Quote::query()->find($id);
        if ($quote === null) {
            return ToolOutcome::error(self::NO_QUOTE);
        }
        if ($quote->state === Quote::ACCEPTED) {
            return ToolOutcome::error(DraftQuoteTool::CLOSED);
        }
        // Setiny procenta z procent jsou týž převod jako haléře z korun: číslo, jak ho řekl, nejvýš se dvěma desetinnými místy.
        $discountBp = self::discountBp($call);
        if ($discountBp === null || $discountBp < 1 || $discountBp > 10000) {
            return ToolOutcome::error(self::NO_PERCENT);
        }
        $bases = self::bases($quote);
        $from = $call->input['from'] ?? null;
        try {
            $base = count($bases) === 1 ? reset($bases) : ($bases[is_string($from) ? $from : ''] ?? null);

            if ($base === null) {
                return self::which($bases, $discountBp);
            }
            // Vybraná cena určuje jen ceny a položky; platnost je vždy z poslední verze, ať doplněná platnost platí.
            $latest = $quote->latestRevision();
            $lost = ReplacedLines::sentence(DraftLines::ofRevision($latest), DraftLines::ofRevision($base[0]), self::LOST_LINES);

            return [$quote, DiscountedTotals::content($base[0], $discountBp, $base[1])->withValidity($latest->valid_until), $lost];
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_WRITTEN.$rejection->getMessage());
        }
    }

    /** Setiny procenta z procent, jak je řekl; `null`, když to číslo nejvýš se dvěma desetinnými místy není. */
    private static function discountBp(ToolCall $call): ?int
    {
        return MoneyInput::minorUnits($call->input['discount_percent'] ?? null);
    }

    /**
     * Ceny, ze kterých jde slevu počítat, podle `from`: verze a jestli z jejích cen před slevou. Je to cena, kterou má
     * zákazník, když v ní sleva už je, i cena před ní, a cena neodeslané verze (před slevou, kterou nese). Když je
     * neodeslaná verze za tutéž cenu jako některá z nich, není to další cena: počítá se z ní, ať její úpravy nezmizí.
     *
     * @return non-empty-array<string, array{0: QuoteRevision, 1: bool}>
     */
    private static function bases(Quote $quote): array
    {
        $latest = $quote->latestRevision();
        $sent = SentQuotes::latest($quote->id);
        if ($sent === null) {
            return [self::FROM_UNSENT => [$latest, true]];
        }
        $bases = [
            ...(DiscountedTotals::isDiscounted($sent) ? [self::FROM_ORIGINAL => [$sent, true]] : []),
            self::FROM_SENT => [$sent, false],
        ];
        if ($sent->id === $latest->id) {
            return $bases;
        }
        $unsent = self::totals($latest, 0, true)?->total;
        $same = $unsent === null ? null : array_find_key($bases, fn (array $base): bool => self::totals($base[0], 0, $base[1])?->total === $unsent);

        return [...$bases, $same ?? self::FROM_UNSENT => [$latest, true]];
    }

    /**
     * Nic se nezapsalo: částky z každého základu, ať vybere řemeslník.
     *
     * @param  non-empty-array<string, array{0: QuoteRevision, 1: bool}>  $bases
     */
    private static function which(array $bases, int $discountBp): ToolOutcome
    {
        $said = '';
        foreach ($bases as $from => [$revision, $beforeDiscount]) {
            $said .= sprintf(self::BASES[$from], self::spoken($revision, 0, $beforeDiscount) ?? self::UNPRICED, self::spoken($revision, $discountBp, $beforeDiscount) ?? self::UNPRICED);
        }

        return ToolOutcome::error(sprintf(self::WHICH, $said.(isset($bases[self::FROM_UNSENT]) ? self::EDITS_LOST : '')));
    }

    /** Částka verze po slevě k vyslovení; `null`, když ji nejde spočítat nebo o ní říct pravdivou větu. */
    private static function spoken(QuoteRevision $revision, int $discountBp, bool $beforeDiscount): ?string
    {
        $totals = self::totals($revision, $discountBp, $beforeDiscount);

        return $totals === null ? null : SpokenAmount::payable($totals->toArray(), $revision->currency);
    }

    /** Součty verze po slevě; `null`, když je nejde spočítat. */
    private static function totals(QuoteRevision $revision, int $discountBp, bool $beforeDiscount): ?ComputedTotals
    {
        try {
            return DiscountedTotals::of($revision, $discountBp, $beforeDiscount);
        } catch (Rejection) {
            return null;
        }
    }

    /**
     * Zapíše verzi, vyřídí čekající otázku zákazníka na slevu a založí kartu k odeslání, nebo nic z toho.
     *
     * @param  array{messages: string, entry_id: string, at: CarbonImmutable}  $heard
     *
     * @throws Rejection
     */
    private function write(ToolCall $call, ToolRun $run, Quote $quote, QuoteContent $content, string $said, array $heard): Result
    {
        $question = $this->asked->waiting($run, $quote, $heard['at']);

        return Transaction::run(function () use ($call, $run, $quote, $content, $said, $heard, $question): Result {
            $edited = self::assertOk($this->actions->run($run->actor(), new EditQuote($quote->id, $quote->version, $content), "{$run->idempotencyKey}:quote"));
            if ($question !== null) {
                self::assertOk($this->actions->run($run->actor(), $this->asked->answer($question, $said, $heard), "{$run->idempotencyKey}:answer"));
            }
            $version = $edited->data['version'] ?? null;

            return $this->card->raise(
                $run->actor(), $run->idempotencyKey, [$quote->id, is_int($version) ? $version : throw new LogicException('Výsledek úpravy nabídky nenese verzi.')],
                $question?->id, $run->turn->id, $call->id, $run->turn->agentVersion,
            );
        });
    }

    /** @throws Rejection */
    private static function assertOk(Result $result): Result
    {
        // Nabídku mezi čtením a zápisem změnil někdo jiný: konflikt verze kód odmítnutí nemá.
        return $result->ok() ? $result : throw new Rejection('quote_discount_failed', self::NOT_WRITTEN.(string) $result->reason);
    }

    /**
     * Připravená nabídka: procento, částka před slevou a po ní, jestli tím má odpověď zákazník, a otázka, kterou řemeslník
     * dostal. Všechno z uloženého, takže obnovený tah řekne totéž; `$changed` (co zmizelo
     * z nabídky a jaké karty se stáhly) jen při zápisu.
     */
    private static function ready(Result $raised, ToolRun $run, ToolCall $call, string $changed = ''): ToolOutcome
    {
        $outcome = ProposeDecision::raised($raised, self::FAILED);
        $card = CardInResult::cardOf($outcome, $run->turn->companyId);
        if ($card === null) {
            return $outcome;
        }
        $percent = SpokenPercent::of(self::discountBp($call) ?? 0);
        $text = CompanyContext::run($run->turn->companyId, function () use ($call, $percent): string {
            $revision = Quote::query()->findOrFail((string) QuoteJob::quoteIdOf($call))->latestRevision();
            $before = self::spoken($revision, 0, true);
            $after = $revision->spokenPayable();

            return $before === null || $after === null ? sprintf(self::READY_UNPRICED, $percent) : sprintf(self::READY, $percent, $before, $after);
        });

        return CardInResult::waiting($outcome->saying($text.($card->follows_id === null ? '' : self::ANSWERED).$changed), $card);
    }
}
