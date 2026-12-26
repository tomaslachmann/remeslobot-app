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
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\QuoteDiscounts\DiscountSendCard;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\DiscountedTotals;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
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
 * a nabídnout k odeslání (Doporučeno)“): „dej mu deset procent“ nebo „dej mu pětistovku dolů“ (#2444) udělá totéž co ťuknutí na volbu slevy. Model pošle
 * nabídku, procento nebo částku a slova řemeslníka; ceny položek sníží kód ({@see DiscountedTotals::content()}), zapíše novou verzi
 * ({@see EditQuote}) a založí kartu „Poslat nabídku?“ ({@see DiscountSendCard}). Čekající otázku zákazníka na slevu tím
 * vyřídí ({@see AskedDiscount}). Vše je jeden celek: když jedna část neprojde, nezapíše se nic a Bára dostane důvod.
 *
 * Z čeho se sleva počítá, má jedno pravidlo ({@see self::bases()}): slevy se nesčítají, nová sleva nahrazuje slevu, která
 * ještě neodešla. Kdykoli jsou ceny, ze kterých ji jde počítat, dvě a řemeslník neřekl kterou, kód nic nezapíše, řekne
 * částku z každé a vybere on (`from`; zakladatel 26. 12. 2026: „Zeptat se znovu“).
 *
 * Totéž platí pro slevu v korunách z nabídky s DPH, když neřekl, jestli je s DPH, nebo bez (`amount_vat`), a když částka na
 * haléř nevyjde ({@see DiscountedTotals::reachable()}): nic se nezapíše a rozhodne on.
 *
 * Zákazníkovi nic neodchází. Slevu na jednu položku nástroj neumí. Jen režim řemeslníka.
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
    private const string DESCRIPTION = 'Zavolej, když ti řemeslník řekne, jakou slevu dát z celé nabídky, v procentech („dej mu deset procent“), nebo v korunách („dej mu pětistovku dolů“), ať už sám od sebe, nebo jako odpověď zákazníkovi, který se na slevu ptal. '
        .'Připraví novou verzi nabídky se slevou a zeptá se ho, jestli ji poslat; send_quote pak nevolej. Zákazníkovi hned nic neodejde. '
        .'Když se zákazník na slevu ptal a čeká to mezi open_proposals, vyřídí se tím i to: close_handoff, answer_card ani write_customer kvůli slevě nevolej, zákazník se ji dozví z nabídky. '
        .'Nová sleva nahradí slevu, která zákazníkovi ještě neodešla („ne, radši patnáct“ → 15). Když chce k takové slevě ještě přidat, zeptej se, kolik to má být celkem. '
        .'Když má zákazník víc nabídek a z rozhovoru není jasné, ze které sleva má být, zeptej se. '
        .'Když chce slevu jen na některou položku, zeptej se na její novou cenu a uprav nabídku přes draft_quote. Procenta ani částky sama nepočítej a jedno na druhé nepřeváděj. Když řekl jen cenu, za kolik to má být, zeptej se, o kolik korun nebo procent má klesnout.';

    private const string QUOTE_DESCRIPTION = 'ID nabídky (nebo adresa quotes/…) z open_proposals, z rozhovoru nebo z výsledku hledání.';

    private const string SAID_DESCRIPTION = 'Jeho slova o slevě, doslova z jeho zprávy, jak je napsal, nic nepřidávej.';

    private const string FROM_DESCRIPTION = 'null; vyplň, až když ti nástroj vrátil víc cen, ze kterých jde slevu počítat, a řemeslník si vybral: original, sent, nebo unsent podle té nabídky.';

    /** Sleva, částka před slevou a po ní. */
    public const string READY = 'Nová verze nabídky se slevou %s je připravená: místo %s teď %s. Zákazníkovi ještě neodešla.';

    /** Totéž u nabídky, o jejíž částce nejde říct pravdivou větu ({@see QuoteRevision::spokenPayable()}). */
    public const string READY_UNPRICED = 'Nová verze nabídky se slevou %s je připravená. Zákazníkovi ještě neodešla.';

    /** Jen když karta opravdu nese odpověď na otázku zákazníka. */
    public const string ANSWERED = ' Otázka zákazníka na slevu je tím vyřízená, slevu se dozví z nabídky, až odejde.';

    private const string FAILED = 'Nabídku se slevou nejde připravit';

    public const string NOT_WRITTEN = 'Sleva se do nabídky nezapsala: ';

    public const string NO_QUOTE = self::NOT_WRITTEN.'nabídku s tímhle quote_id ve firmě nenajdu. Najdi ji mezi záznamy.';

    public const string WHICH = self::NOT_WRITTEN.'jde počítat z víc cen a vybrat musí řemeslník. Řekni mu výsledné částky, zeptej se, kterou myslel, a pak to pošli znovu s from.%s';

    /** Základ slevy a částka před slevou a po ní, podle `from`. */
    public const array BASES = [
        self::FROM_ORIGINAL => ' original: z ceny před slevou, kterou zákazník už dostal (%s), vyjde %s.',
        self::FROM_SENT => ' sent: z ceny, kterou má zákazník teď (%s), vyjde %s.',
        self::FROM_UNSENT => ' unsent: z novější verze, kterou zákazník ještě nedostal (%s), vyjde %s.',
    ];

    /** Sleva v korunách, u které neřekl, jestli je s DPH, a cena, ze které se počítá, je jasná. */
    public const string WHICH_VAT = self::NOT_WRITTEN.'řemeslník neřekl, jestli je sleva s DPH, nebo bez DPH. Řekni mu obě výsledné částky, zeptej se, jak to myslel, a pak to pošli znovu s amount_vat a se stejným from.%s';

    /** Totéž, když není jasné ani, ze které ceny. */
    public const string AND_VAT = ' Neřekl ani, jestli je sleva s DPH, nebo bez DPH: zeptej se i na to a pošli to v amount_vat.';

    /** Sleva, částka před ní a po ní podle `amount_vat`. */
    public const array READINGS = [
        SaidDiscount::WITH_VAT => ' with_vat: když je sleva s DPH, místo %s vyjde %s.',
        SaidDiscount::WITHOUT_VAT => ' without_vat: když je sleva bez DPH, místo %s vyjde %s.',
    ];

    /** Chtěná sleva, blízká, která vyjde, částka před ní a po ní a blízká sleva jako číslo do `discount_amount`. */
    public const string INEXACT = self::NOT_WRITTEN.'sleva přesně %s nevyjde, protože ceny za jednotku jsou zaokrouhlené na haléře. Na haléř vyjde sleva %s: místo %s vyjde %s. Řekni to řemeslníkovi a zeptej se, jestli takhle může být; když ano, pošli to znovu s discount_amount %s a jinak stejně.';

    /** Totéž, když žádná blízká sleva přesně nevyjde. */
    public const string IMPOSSIBLE = self::NOT_WRITTEN.'sleva přesně %s nevyjde, protože ceny za jednotku jsou zaokrouhlené na haléře. Řekni to řemeslníkovi a zeptej se na jinou částku nebo na procenta.';

    /** Místo částky u ceny, která je menší než sleva. */
    private const string BELOW_ZERO = 'míň než nula, z téhle ceny to nejde';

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
                ...SaidDiscount::properties(),
                'said' => ['type' => 'string', 'minLength' => HisWordsInTurn::MIN_LENGTH, 'description' => self::SAID_DESCRIPTION],
                'from' => ['type' => ['string', 'null'], 'enum' => [self::FROM_ORIGINAL, self::FROM_SENT, self::FROM_UNSENT, null], 'description' => self::FROM_DESCRIPTION],
            ],
            'required' => ['quote_id', 'discount_percent', 'discount_amount', 'amount_vat', 'said', 'from'],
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
        $bases = self::bases($quote);
        $from = $call->input['from'] ?? null;
        $chosen = count($bases) === 1 ? $bases : array_intersect_key($bases, [is_string($from) ? $from : '' => true]);
        [$revision, $beforeDiscount] = reset($chosen) ?: reset($bases);
        $readings = SaidDiscount::readings($call, self::hasVat($revision));
        if (is_string($readings)) {
            return ToolOutcome::error($readings);
        }
        if ($chosen === []) {
            return self::whichBase($bases, $readings);
        }
        if (count($readings) > 1) {
            return self::whichVat($revision, $beforeDiscount, $readings);
        }
        $discount = reset($readings);
        try {
            $reachable = DiscountedTotals::reachable($revision, $discount, $beforeDiscount);
            if ($reachable != $discount) {
                return self::inexact($revision, $beforeDiscount, $discount, $reachable);
            }
            // Vybraná cena určuje jen ceny a položky; platnost je vždy z poslední verze, ať doplněná platnost platí.
            $latest = $quote->latestRevision();
            $lost = ReplacedLines::sentence(DraftLines::ofRevision($latest), DraftLines::ofRevision($revision), self::LOST_LINES);

            return [$quote, DiscountedTotals::content($revision, $discount, $beforeDiscount)->withValidity($latest->valid_until), $lost];
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_WRITTEN.$rejection->getMessage());
        }
    }

    /** Je v ceně verze DPH? Podle cen před slevou, ať to platí i po slevě na nulu. */
    private static function hasVat(QuoteRevision $revision): bool
    {
        return (self::before($revision, true)->vat ?? 0) !== 0;
    }

    /** Součty verze před novou slevou; `null`, když je nejde spočítat. */
    private static function before(QuoteRevision $revision, bool $beforeDiscount): ?ComputedTotals
    {
        try {
            return DiscountedTotals::of($revision, new PercentDiscount(0), $beforeDiscount);
        } catch (Rejection) {
            return null;
        }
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
        $unsent = self::before($latest, true)?->total;
        $same = $unsent === null ? null : array_find_key($bases, fn (array $base): bool => self::before(...$base)?->total === $unsent);

        return [...$bases, $same ?? self::FROM_UNSENT => [$latest, true]];
    }

    /**
     * Není jasné, ze které ceny: nic se nezapsalo, řemeslník dostane částky ze všech, u korun i podle DPH, když ho neřekl.
     *
     * @param  non-empty-array<string, array{0: QuoteRevision, 1: bool}>  $bases
     * @param  non-empty-array<string, Discount>  $readings
     */
    private static function whichBase(array $bases, array $readings): ToolOutcome
    {
        $said = '';
        $vat = count($readings) > 1;
        foreach ($bases as $from => [$revision, $beforeDiscount]) {
            $after = array_map(fn (string $reading): string => ($vat ? "{$reading} " : '').self::spoken($revision, $readings[$reading], $beforeDiscount), array_keys($readings));
            $said .= sprintf(self::BASES[$from], self::spoken($revision, new PercentDiscount(0), $beforeDiscount), implode(', ', $after));
        }

        return ToolOutcome::error(sprintf(self::WHICH, $said.(isset($bases[self::FROM_UNSENT]) ? self::EDITS_LOST : '').($vat ? self::AND_VAT : '')));
    }

    /**
     * Neřekl, jestli je částka s DPH: nic se nezapsalo, řemeslník dostane obě výsledné částky.
     *
     * @param  non-empty-array<string, Discount>  $readings
     */
    private static function whichVat(QuoteRevision $revision, bool $beforeDiscount, array $readings): ToolOutcome
    {
        $said = '';
        foreach ($readings as $reading => $discount) {
            $said .= sprintf(self::READINGS[$reading], self::spoken($revision, new PercentDiscount(0), $beforeDiscount), self::spoken($revision, $discount, $beforeDiscount));
        }

        return ToolOutcome::error(sprintf(self::WHICH_VAT, $said));
    }

    /** Částka na haléř nevyjde: nic se nezapsalo, řemeslník dostane blízkou, která vyjde. */
    private static function inexact(QuoteRevision $revision, bool $beforeDiscount, Discount $discount, ?Discount $reachable): ToolOutcome
    {
        return ToolOutcome::error($reachable === null
            ? sprintf(self::IMPOSSIBLE, $discount->spoken())
            : sprintf(self::INEXACT, $discount->spoken(), $reachable->spoken(), self::spoken($revision, new PercentDiscount(0), $beforeDiscount), self::spoken($revision, $reachable, $beforeDiscount), MoneyInput::number($reachable->value())));
    }

    /** Částka verze po slevě k vyslovení, nebo proč ji říct nejde. */
    private static function spoken(QuoteRevision $revision, Discount $discount, bool $beforeDiscount): string
    {
        try {
            return SpokenAmount::payable(DiscountedTotals::of($revision, $discount, $beforeDiscount)->toArray(), $revision->currency) ?? self::UNPRICED;
        } catch (Rejection $rejection) {
            return $rejection->reasonCode === AmountDiscount::OVER_PRICE ? self::BELOW_ZERO : self::UNPRICED;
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
     * Připravená nabídka: sleva, částka před slevou a po ní, jestli tím má odpověď zákazník, a otázka, kterou řemeslník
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
        $text = CompanyContext::run($run->turn->companyId, function () use ($call): string {
            $revision = Quote::query()->findOrFail((string) QuoteJob::quoteIdOf($call))->latestRevision();
            $readings = SaidDiscount::readings($call, self::hasVat($revision));
            $discount = is_array($readings) ? reset($readings)->spoken() : throw new LogicException('Zapsanou slevu z volání nejde přečíst.');
            $totals = self::before($revision, true);
            $before = $totals === null ? null : SpokenAmount::payable($totals->toArray(), $revision->currency);
            $after = $revision->spokenPayable();

            return $before === null || $after === null ? sprintf(self::READY_UNPRICED, $discount) : sprintf(self::READY, $discount, $before, $after);
        });

        return CardInResult::waiting($outcome->saying($text.($card->follows_id === null ? '' : self::ANSWERED).$changed), $card);
    }
}
