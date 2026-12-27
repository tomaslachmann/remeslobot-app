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
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\QuoteDiscounts\DiscountSendCard;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\DiscountLines;
use App\Domain\Quotes\Discount\Targets\DiscountTarget;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Support\Database\Transaction;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Sleva z nabídky řečená větou `discount_quote` (story #47, #1819, #2444; zakladatel 25. 12. 2026: „Připravit novou verzi
 * a nabídnout k odeslání (Doporučeno)“): „dej mu deset procent“, „dej mu pětistovku dolů“ nebo „na obklad mu dej deset
 * procent“ udělá totéž co ťuknutí na volbu slevy. Model pošle nabídku, slevu, na co je ({@see SaidDiscount}) a slova
 * řemeslníka; sleva je řádek nabídky, který dopočítá kód ({@see DiscountLines}; zakladatel 27. 12. 2026), ten zapíše novou
 * verzi ({@see EditQuote}) a založí kartu „Poslat nabídku?“ ({@see DiscountSendCard}). Čekající otázku zákazníka na slevu
 * tím vyřídí ({@see AskedDiscount}). Vše je jeden celek: když jedna část neprojde, nezapíše se nic a Bára dostane důvod.
 *
 * Z čeho se sleva počítá, má jedno pravidlo ({@see self::bases()}): slevy na totéž se nesčítají, nová sleva nahrazuje
 * slevu, která ještě neodešla. Kdykoli jsou ceny, ze kterých ji jde počítat, dvě a řemeslník neřekl kterou, kód nic
 * nezapíše, řekne částku z každé a vybere on (`from`; zakladatel 26. 12. 2026: „Zeptat se znovu“).
 *
 * Stejnou cestou jde slevu zrušit (`remove`). Zákazníkovi nic neodchází. Jen režim řemeslníka.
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
    private const string DESCRIPTION = 'Zavolej, když ti řemeslník řekne, jakou slevu dát z nabídky, v procentech („dej mu deset procent“), nebo v korunách („dej mu pětistovku dolů“), ať už sám od sebe, nebo jako odpověď zákazníkovi, který se na slevu ptal. '
        .'Sleva se do nabídky zapíše jako samostatný řádek, ceny položek se nemění. Slevu jen na jednu položku („na obklad mu dej deset procent“) pošli s line_key. '
        .'Připraví novou verzi nabídky se slevou a zeptá se ho, jestli ji poslat; send_quote pak nevolej. Zákazníkovi hned nic neodejde. '
        .'Když se zákazník na slevu ptal a čeká to mezi open_proposals, vyřídí se tím i to: close_handoff, answer_card ani write_customer kvůli slevě nevolej, zákazník se ji dozví z nabídky. '
        .'Nová sleva nahradí slevu na totéž, která zákazníkovi ještě neodešla („ne, radši patnáct“ → 15). Když chce k takové slevě ještě přidat, zeptej se, kolik to má být celkem. Když chce slevu zrušit, pošli remove true. '
        .'Když má zákazník víc nabídek a z rozhovoru není jasné, ze které sleva má být, zeptej se. '
        .'Procenta ani částky sama nepočítej a jedno na druhé nepřeváděj. Když řekl novou cenu („obklad dej za 300“, „udělej to za osm tisíc“), není to sleva: cenu položky změň přes draft_quote, u ceny za celou nabídku se zeptej, o kolik korun nebo procent má klesnout.';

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

    /** Místo částky u ceny, která je menší než sleva. */
    private const string BELOW_ZERO = 'míň než nula, z téhle ceny to nejde';

    /** Sleva na položku, která ve verzi, ze které se sleva počítá, není. */
    public const string NO_ITEM = self::NOT_WRITTEN.'slevu %s nejde zapsat, položka s tímhle line_key ve verzi nabídky, ze které se má sleva počítat, není. line_key položky vezmi z lines v záznamu nabídky (get_record); řádek slevy (origin discount) ho nemá. Když si nejsi jistá, ke které položce sleva patří, zeptej se řemeslníka.';

    public const string NO_DISCOUNT = self::NOT_WRITTEN.'takovou slevu nabídka nemá, není co rušit. Slevy jsou v lines záznamu nabídky jako řádky s origin discount.';

    /** Částka nabídky bez zrušené slevy. */
    public const string REMOVED = 'Nová verze nabídky bez té slevy je připravená: teď %s. Zákazníkovi ještě neodešla.';

    public const string REMOVED_UNPRICED = 'Nová verze nabídky bez té slevy je připravená. Zákazníkovi ještě neodešla.';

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
            'required' => ['quote_id', ...array_keys(SaidDiscount::properties()), 'said', 'from'],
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
        $latest = $quote->latestRevision();
        $target = SaidDiscount::target($call);
        try {
            $bases = SaidDiscount::removes($call) ? [self::FROM_UNSENT => [$latest, self::without($latest, $target)]] : self::bases($quote, $target);
            $from = $call->input['from'] ?? null;
            $chosen = count($bases) === 1 ? $bases : array_intersect_key($bases, [is_string($from) ? $from : '' => true]);
            [$revision, $base] = reset($chosen) ?: reset($bases);
            $discount = SaidDiscount::discount($call, $base->withDiscounts([])->totals()->vat !== 0);
            if (is_string($discount)) {
                return ToolOutcome::error($discount);
            }
            if ($discount === null) {
                return $base == $latest->content() ? ToolOutcome::error(self::NO_DISCOUNT) : [$quote, $base, ''];
            }
            $applied = new AppliedDiscount($discount, $target);
            if ($chosen === []) {
                return self::whichBase($bases, $applied);
            }
            if ($target->scope($base->lines) === []) {
                return ToolOutcome::error(sprintf(self::NO_ITEM, $discount->spoken()));
            }
            // Vybraná cena určuje jen ceny a položky; platnost je vždy z poslední verze, ať doplněná platnost platí.
            $content = $base->withDiscount($applied)->withValidity($latest->valid_until);
            $content->totals();
            $lost = ReplacedLines::sentence(DraftLines::ofRevision($latest), DraftLines::ofRevision($revision), self::LOST_LINES);

            return [$quote, $content, $lost];
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_WRITTEN.$rejection->getMessage());
        }
    }

    /**
     * Ceny, ze kterých jde slevu na `$target` počítat, podle `from`: verze a její obsah, ke kterému se sleva přidá. Je to
     * cena, kterou má zákazník, když v ní sleva na totéž už je (nová sleva pak stojí vedle ní), i cena před ní, a cena
     * neodeslané verze bez slevy na totéž, kterou nese. Když je neodeslaná verze za tutéž cenu jako některá z nich, není
     * to další cena: počítá se z ní, ať její úpravy nezmizí.
     *
     * @return non-empty-array<string, array{0: QuoteRevision, 1: QuoteContent}>
     *
     * @throws Rejection když verzi nejde přečíst
     */
    private static function bases(Quote $quote, DiscountTarget $target): array
    {
        $latest = $quote->latestRevision();
        $sent = SentQuotes::latest($quote->id);
        if ($sent === null) {
            return [self::FROM_UNSENT => [$latest, self::without($latest, $target)]];
        }
        $original = self::without($sent, $target);
        $bases = [
            ...($original == $sent->content() ? [] : [self::FROM_ORIGINAL => [$sent, $original]]),
            self::FROM_SENT => [$sent, $sent->content()],
        ];
        if ($sent->id === $latest->id) {
            return $bases;
        }
        $unsent = self::without($latest, $target);
        $total = self::total($unsent);
        $same = $total === null ? null : array_find_key($bases, fn (array $base): bool => self::total($base[1]) === $total);

        return [...$bases, $same ?? self::FROM_UNSENT => [$latest, $unsent]];
    }

    /**
     * Obsah verze bez slev na `$target`. Sleva z celé nabídky zapsaná před #2444 je v cenách položek
     * ({@see QuoteRevision::content()}): bez ní mají položky cenu před ní.
     *
     * @throws Rejection když verzi nejde přečíst
     */
    private static function without(QuoteRevision $revision, DiscountTarget $target): QuoteContent
    {
        $content = $revision->content();
        $whole = count($target->scope($content->lines)) === count($content->lines);

        return ($whole ? $revision->content(restored: true) : $content)->without($target);
    }

    /** Celkem z obsahu; `null`, když ho nejde spočítat. */
    private static function total(QuoteContent $content): ?int
    {
        try {
            return $content->totals()->total;
        } catch (Rejection) {
            return null;
        }
    }

    /**
     * Není jasné, ze které ceny: nic se nezapsalo, řemeslník dostane částky ze všech.
     *
     * @param  non-empty-array<string, array{0: QuoteRevision, 1: QuoteContent}>  $bases
     */
    private static function whichBase(array $bases, AppliedDiscount $discount): ToolOutcome
    {
        $said = '';
        foreach ($bases as $from => [, $base]) {
            $said .= sprintf(self::BASES[$from], self::spoken($base), self::spoken($base->withDiscount($discount)));
        }

        return ToolOutcome::error(sprintf(self::WHICH, $said.(isset($bases[self::FROM_UNSENT]) ? self::EDITS_LOST : '')));
    }

    /** Částka verze bez slev k vyslovení; `null`, když ji říct nejde. */
    private static function spokenWithoutDiscounts(QuoteRevision $revision): ?string
    {
        try {
            return SpokenAmount::payable($revision->content()->withDiscounts([])->totals()->toArray(), $revision->currency);
        } catch (Rejection) {
            return null;
        }
    }

    /**
     * Položky verze, podle kterých se sleva na položku jmenuje; žádné, když verzi nejde přečíst.
     *
     * @return list<QuoteLine>
     */
    private static function items(QuoteRevision $revision): array
    {
        try {
            return $revision->content()->lines;
        } catch (Rejection) {
            return [];
        }
    }

    /** Částka obsahu k vyslovení, nebo proč ji říct nejde. */
    private static function spoken(QuoteContent $content): string
    {
        try {
            return SpokenAmount::payable($content->totals()->toArray(), 'CZK') ?? self::UNPRICED;
        } catch (Rejection $rejection) {
            return $rejection->reasonCode === Discount::OVER_PRICE ? self::BELOW_ZERO : self::UNPRICED;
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
     * Připravená nabídka: sleva, částka bez slev a s nimi, jestli tím má odpověď zákazník, a otázka, kterou řemeslník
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
            $after = $revision->spokenPayable();
            if (SaidDiscount::removes($call)) {
                return $after === null ? self::REMOVED_UNPRICED : sprintf(self::REMOVED, $after);
            }
            // Nová sleva je mezi slevami verze poslední.
            $discounts = $revision->discounts();
            $discount = (end($discounts) ?: throw new LogicException('Zapsaná verze slevu nenese.'))->spoken(self::items($revision));
            $before = self::spokenWithoutDiscounts($revision);

            return $before === null || $after === null ? sprintf(self::READY_UNPRICED, $discount) : sprintf(self::READY, $discount, $before, $after);
        });

        return CardInResult::waiting($outcome->saying($text.($card->follows_id === null ? '' : self::ANSWERED).$changed), $card);
    }
}
