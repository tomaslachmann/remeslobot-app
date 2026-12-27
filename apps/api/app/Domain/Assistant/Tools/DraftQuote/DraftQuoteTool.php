<?php

namespace App\Domain\Assistant\Tools\DraftQuote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ProposeInvoice\ReplacedLines;
use App\Domain\Assistant\Tools\ProposeInvoice\SaidInvoiceLines;
use App\Domain\Assistant\Tools\QuoteCards\QuoteCards;
use App\Domain\Assistant\Tools\SendQuote\QuoteSendCards;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\WithdrawQuote\WithdrawQuoteTool;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Commands\WithdrawQuote\WithdrawQuoteCommand;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\DiscountLines;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Koncept nabídky z věty řemeslníka `draft_quote` (#1529, story #47): „Novákovi nabídka: dlažba 12 m² po 1 400,
 * práce 18 000.“ Model pošle zakázku (nebo zákazníka), nebo `quote_id` upravované nabídky, úplný seznam položek
 * a platnost ve dnech; kód zakázku ověří ({@see QuoteJob}), položky převede a ocení stejnou cestou jako koncept
 * faktury ({@see SaidInvoiceLines}, {@see DraftLines::quoteContent()}; den plnění je dnešek firmy, jen pro sazbu)
 * a založí nabídku (`CreateQuote`), nebo zapíše novou verzi (`EditQuote`: koncept se přepíše, po odeslané verzi vznikne
 * nová). Platnost řeší {@see QuoteValidity}. Výsledek nese `quote_id`, verzi, `revision_no` a součty z kódu; Bára nepočítá.
 *
 * Nic neodchází zákazníkovi: odeslání nabídky je karta „Poslat nabídku?“ (`send_quote`, #1531); čekající karty nabídky
 * (odeslání i stažení `withdraw_quote`, #1541), které nová verze předběhla, úprava stáhne ({@see self::STALE_CARDS}). Ceny bere z ceníku v okamžiku volání,
 * náhled, proti kterému by se ceník kontroloval (`PriceListCheck`, #99), tu není, stejně jako u faktury z věty.
 *
 * Třída nástroje je založení nabídky (volné za uživatele, zákazník nikdy). Jen v režimu řemeslník; vlastníka od člena
 * nástroj nerozlišuje.
 */
final readonly class DraftQuoteTool implements TurnTool
{
    public const string NAME = 'draft_quote';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_QUOTE = 'Nabídka se nezměnila: nabídku s tímhle quote_id ve firmě nenajdu. Pošli quote_id z výsledku draft_quote, nebo novou nabídku bez quote_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string CLOSED = 'Nabídka se nezměnila: zákazník ji už přijal a přijatou nabídku upravit nejde. '
        .'Řekni to řemeslníkovi a nabídni mu, že změnu nebo vícepráce dáš do nové nabídky téže zakázky (draft_quote s job_id, bez quote_id).';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string DRAFTED = 'Koncept nabídky je uložený, zákazníkovi nic neodešlo. Řekni řemeslníkovi částku z payable_said tak, jak je; sama nic nepočítej. '
        .'Až budeš tuhle nabídku upravovat, pošli její quote_id a u položek, které v ní už jsou, jejich line_key z lines.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ESTIMATED = ' Sazba DPH u položek %s je jen odhad výchozí sazbou firmy. '.SaidInvoiceLines::ASK_RATE.' Až ji řekne, pošli draft_quote znovu s quote_id, všemi položkami a u těchto s vat_code.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string INTO_DRAFT = ' Zakázka už měla rozpracovaný koncept nabídky, takže nová nabídka nevznikla a položky se zapsaly do něj (jeho quote_id je výše).';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string REPLACED = ' Koncept měl i položky, které v novém seznamu nejsou, a ty z něj zmizely: %s. Seznam položek nahrazuje celý koncept; jestli mají platit i ty, řekni to řemeslníkovi a pošli draft_quote znovu se všemi položkami najednou.';

    /** Slevy na položku, která v novém seznamu není (#2444). TODO(#746): změna textu pro model bez evalu. */
    public const string DISCOUNTS_GONE = ' Sleva na položku, která v nabídce už není, zmizela s ní: %s. Řekni to řemeslníkovi.';

    /** Za odmítnutím, protože sleva nabídky by po úpravě nevyšla (#2444). TODO(#746): změna textu pro model bez evalu. */
    public const string DISCOUNT_BLOCKS = ' Nabídka má slevu, která po téhle úpravě nevyjde. Řekni to řemeslníkovi a zeptej se, jestli má sleva zmizet, nebo být jiná; slevu změníš nebo zrušíš přes discount_quote a pak pošli úpravu znovu.';

    /** Kódy odmítnutí, za která patří {@see self::DISCOUNT_BLOCKS}. */
    private const array DISCOUNT_CODES = [Discount::OVER_PRICE, DiscountLines::NOTHING];

    /** Klíče řádků z volání nesedí na položky upravované nabídky (#2444). TODO(#746): změna textu pro model bez evalu. */
    public const string LINE_KEYS = 'Nabídka se nezměnila: line_key u položek nesedí. U každé položky, která v nabídce už je, pošli její line_key z výsledku draft_quote nebo z lines v záznamu nabídky (get_record; u nabídky s rozpracovanou úpravou z unsent_lines), každý nejvýš jednou; u nové položky null. Řádek slevy line_key nemá.';

    /** Nabídka má slevu na položku a volání neřeklo, která položka je která (#2444). TODO(#746): změna textu pro model bez evalu. */
    public const string KEYS_FOR_DISCOUNT = 'Nabídka se nezměnila: má slevu na položku a bez line_key nejde poznat, jestli ta položka v nabídce zůstává. Pošli úpravu znovu a u každé položky, která v nabídce už je, její line_key z lines v záznamu nabídky (get_record; u nabídky s rozpracovanou úpravou z unsent_lines); u nové položky null. Položka, kterou v seznamu nepošleš, zmizí i se svou slevou. Když v nabídce nemá zůstat žádná dosavadní položka, zruš nejdřív slevu na položku přes discount_quote (remove true s jejím line_key) a pak pošli úpravu znovu.';

    private const string LINE_KEY_DESCRIPTION = 'U položky, která v upravované nabídce už je, její line_key z výsledku draft_quote nebo z lines v záznamu nabídky (u nabídky s rozpracovanou úpravou z unsent_lines), i když se jí mění název, cena nebo místo; u nové položky a u nové nabídky null.';

    /** TODO(#746): změna textu pro model bez evalu. */
    /** Karty nabídky, které nová verze předběhne, a co o jejich stažení řekne model. */
    public const array STALE_CARDS = [
        SendQuoteCommand::NAME => QuoteSendCards::STALE_WITHDRAWN,
        WithdrawQuoteCommand::NAME => WithdrawQuoteTool::STALE_WITHDRAWN,
    ];

    private const string DESCRIPTION = 'Založí z toho, co řemeslník řekl, koncept cenové nabídky k zakázce, nebo jeho nabídku upraví. Zákazníkovi nic neodejde. '
        .'Novou nabídku: pošli job_id zakázky; když ho nemáš, pošli jméno zákazníka v name (nebo jeho person_id) a nástroj vezme jeho jedinou otevřenou zakázku, jinak ti řekne, na co se zeptat. Zakázku kvůli nabídce nezakládej. '
        .'Úpravu (jiná cena, položka navíc nebo pryč): pošli quote_id nabídky z výsledku tohoto nástroje; bez quote_id se zapíše do rozpracovaného konceptu nabídky zakázky, a jen když žádný není, vznikne nová nabídka. '
        .'Seznam položek je vždy úplný a nahradí položky nabídky, takže pošli všechny položky, které v ní mají být, i ty dřívější. '
        .'Řádky slev (v záznamu nabídky mají origin discount) mezi položky neposílej: slevu si nabídka drží sama a po úpravě ji nástroj dopočítá znovu; slevu měníš přes discount_quote. '
        .'U položky z ceníku pošli price_list_item_id z výsledku hledání; jednotku a cenu jen tehdy, když je řemeslník řekl. '
        .'U ostatních položek pošli jednotku a cenu za jednotku, jak je řekl; cenu za celou práci pošli s jednotkou lump_sum a množstvím 1. '
        .'Sazbu DPH pošli, jen když ji řekl. Nic nedopočítávej a nedomýšlej; když cenu nebo jednotku neřekl, zeptej se ho. '
        .'valid_days je, na kolik dní nabídka platí, jak to řekl řemeslník nebo jak plyne z dohody o platnosti nabídek; když to nevíš, pošli null a nástroj ti řekne, co dál. U úpravy null platnost nechá. '
        .'Částku nabídky ti vrátí nástroj; řekni ji tak, jak je.';

    public function __construct(private Actions $actions, private QuoteCards $quoteCards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $nullable = fn (string $type, string $description) => ['type' => [$type, 'null'], 'description' => $description];

        return new Tool(self::NAME, self::DESCRIPTION, (string) json_encode([
            'type' => 'object',
            'properties' => [
                'quote_id' => $nullable('string', 'ID upravované nabídky z výsledku draft_quote; null u nové nabídky.'),
                'job_id' => $nullable('string', 'ID zakázky nové nabídky z kontextu nebo z výsledku hledání; null, když znáš jen zákazníka nebo upravuješ.'),
                'name' => $nullable('string', 'Jméno zákazníka v 1. pádě, když job_id ani quote_id nemáš; jinak null.'),
                'person_id' => $nullable('string', 'ID nebo adresa zákazníka (people/…) z předchozího výsledku, když jménu odpovídalo víc lidí; jinak null.'),
                'lines' => ['type' => 'array', 'description' => 'Všechny položky nabídky v pořadí.', 'items' => SaidInvoiceLines::schema(extra: ['line_key' => ['type' => ['integer', 'null'], 'description' => self::LINE_KEY_DESCRIPTION]])],
                'valid_days' => $nullable('integer', 'Na kolik dní od dneška nabídka platí; null, když to nevíš, nebo u úpravy beze změny platnosti.'),
            ],
            'required' => ['quote_id', 'job_id', 'name', 'person_id', 'lines', 'valid_days'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function riskType(): string
    {
        return CreateQuote::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        $quote = self::quoteId($call);

        return $quote === null ? JobPerson::ofJob($call, $turn) : QuoteJob::customerOf($quote, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    /**
     * Nová nabídka nebo nová verze s částkou z kódu, nebo proč nevznikla. Bez `quote_id` zapíše do rozpracovaného konceptu
     * nabídky zakázky ({@see QuoteJob::draft()}), jako faktura do čekajícího konceptu; novou nabídku založí, jen když
     * zakázka koncept nemá. Obnovený tah se nejdřív podívá, jestli zápis pod klíčem volání už proběhl, a řekne totéž
     * jako původní tah, jen bez výčtu zmizelých položek (ten jde říct jen při zápisu, jako u faktury).
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $company = $run->turn->companyId;
        $key = "{$run->idempotencyKey}:quote";
        $intoDraft = self::quoteId($call) === null;
        foreach ([CreateQuote::class, EditQuote::class] as $type) {
            $done = $this->actions->completed($run->actor(), $type, $key);
            if ($done !== null) {
                return CompanyContext::run($company, fn () => $this->outcome($done, $intoDraft && $type === EditQuote::class, ''));
            }
        }
        $prepared = CompanyContext::run($company, fn () => $this->prepare($call, $run));
        if ($prepared instanceof ToolOutcome) {
            return $prepared;
        }
        [$command, $before, $lines, $discounts, $items] = $prepared;
        $result = $this->actions->run($run->actor(), $command, $key);
        $replaced = $result->ok() && $before !== [] ? ReplacedLines::sentence($before, $lines, self::REPLACED) : '';
        $replaced .= $result->ok() ? CompanyContext::run($company, fn (): string => self::discountsGone($discounts, $items, $result)) : '';
        // Nová verze předběhla čekající karty nabídky (#1531, #1541): stáhnou se, ať řemeslník neschvaluje starou.
        $version = $result->data['version'] ?? null;
        $stale = $result->ok() && $command instanceof EditQuote && is_int($version) ? $this->quoteCards->withdrawStale($run, $command->quoteId, $version, self::STALE_CARDS) : '';

        return CompanyContext::run($company, fn () => $this->outcome($result, $intoDraft && $command instanceof EditQuote, $replaced.$stale));
    }

    /**
     * Příkaz zápisu, položky upravované verze, které nepokračují klíčem, a nové položky bez klíče, nebo rada modelu: nabídka z `quote_id`, jinak zakázka a její
     * rozpracovaný koncept, položky a platnost.
     *
     * @return array{0: CreateQuote|EditQuote, 1: list<DraftLine>, 2: list<DraftLine>, 3: list<AppliedDiscount>, 4: list<QuoteLine>}|ToolOutcome
     *                                                                                                                                           druhé položky jsou nové, ostatní a slevy z verze před úpravou
     */
    private function prepare(ToolCall $call, ToolRun $run): array|ToolOutcome
    {
        $quote = null;
        $given = $call->input['quote_id'] ?? null;
        if (is_string($given) && trim($given) !== '') {
            $id = self::quoteId($call);
            $quote = $id === null ? null : Quote::query()->find($id);
            if ($quote === null) {
                return ToolOutcome::error(self::NO_QUOTE);
            }
        }
        $job = $quote === null ? QuoteJob::of($call, $run->turn) : Job::query()->findOrFail($quote->job_id);
        if ($job instanceof ToolOutcome) {
            return $job;
        }
        $quote ??= QuoteJob::draft($job);
        try {
            $prices = CompanyPrices::current([]);
            // TODO(#524): řádky upravované verze (`DraftLines::ofRevision()`) sem nejdou, takže úprava nabídky větou s
            // vyřazenou položkou ceníku dál neprojde.
            $priced = DraftLines::priced(SaidInvoiceLines::from($call->input['lines'] ?? null), $prices, $prices->taxableDate, PaymentMethod::Cashless);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(QuoteJob::NOT_DRAFTED.$rejection->getMessage());
        }
        $current = $quote?->latestRevision();
        $validUntil = QuoteValidity::of($call->input['valid_days'] ?? null, $prices->taxableDate, $job, $current, $run->turn->startedAt);
        if ($validUntil instanceof ToolOutcome) {
            return $validUntil;
        }
        try {
            $stored = $current?->content();
        } catch (Rejection $rejection) {
            return ToolOutcome::error(QuoteJob::NOT_DRAFTED.$rejection->getMessage());
        }
        $keys = self::lineKeys($call, $stored);
        if ($keys instanceof ToolOutcome) {
            return $keys;
        }
        $content = $priced->quoteContent($validUntil)->continuing($keys);
        // Volání neřeklo klíč u žádné položky a některá sleva verze by tím zmizela: bez klíčů nejde poznat, jestli
        // položka se slevou zůstává, takže se nezapíše nic. Nabídka bez slevy na položku se bez klíčů přepíše celá.
        // Přijatou nabídku upravit nejde vůbec: tu odmítne zápis svou větou, rada o klíčích by Báru jen zdržela.
        if ($quote?->state !== Quote::ACCEPTED && array_filter($keys, is_int(...)) === [] && array_any($stored->discounts ?? [], fn (AppliedDiscount $discount): bool => $discount->target->scope($content->lines) === [])) {
            return ToolOutcome::error(self::KEYS_FOR_DISCOUNT);
        }
        $command = $quote === null ? new CreateQuote($job->id, $content) : new EditQuote($quote->id, $quote->version, $content);

        // Položka, jejíž klíč v novém seznamu pokračuje, nezmizela, ani když má jiný název: do výčtu zmizelých nejde
        // ona ani její pokračování.
        $gone = array_values(array_filter($current === null ? [] : DraftLines::ofRevision($current), fn (int $index): bool => ! in_array($stored?->lines[$index]->key, $keys, true), ARRAY_FILTER_USE_KEY));
        $added = array_values(array_filter($priced->lines, fn (int $index): bool => $keys[$index] === null, ARRAY_FILTER_USE_KEY));

        return [$command, $gone, $added, $stored->discounts ?? [], $stored->lines ?? []];
    }

    /**
     * Klíče řádků položek z volání, ve stejném pořadí (`null` = nová položka), nebo rada modelu: klíč musí být klíč
     * položky upravované verze `$stored` a nejvýš u jedné položky.
     *
     * @return list<int|null>|ToolOutcome
     */
    private static function lineKeys(ToolCall $call, ?QuoteContent $stored): array|ToolOutcome
    {
        $lines = $call->input['lines'] ?? null;
        $keys = array_map(fn (mixed $line): ?int => is_array($line) && is_int($line['line_key'] ?? null) ? $line['line_key'] : null, is_array($lines) ? array_values($lines) : []);
        $given = array_filter($keys, is_int(...));
        $known = array_map(fn (QuoteLine $line): ?int => $line->key, $stored->lines ?? []);
        if (count($given) !== count(array_unique($given)) || array_diff($given, $known) !== []) {
            return ToolOutcome::error(self::LINE_KEYS);
        }

        return $keys;
    }

    /**
     * Věta o slevách, které verze před úpravou měla a zapsaná verze nemá: sleva na položku, která v seznamu není.
     *
     * @param  list<AppliedDiscount>  $before
     * @param  list<QuoteLine>  $items  položky verze před úpravou, podle kterých se zmizelá sleva jmenuje
     */
    private static function discountsGone(array $before, array $items, Result $result): string
    {
        $revisionId = $result->data['revision_id'] ?? null;
        $kept = QuoteRevision::query()->whereKey(is_string($revisionId) ? $revisionId : '')->first()?->discounts() ?? [];
        $gone = array_filter($before, fn (AppliedDiscount $discount): bool => ! in_array($discount, $kept, false));

        return $gone === [] ? '' : sprintf(self::DISCOUNTS_GONE, implode('; ', array_map(fn (AppliedDiscount $discount): string => $discount->spoken($items), $gone)));
    }

    /** Výsledek zápisu pro model: nabídka, verze a součty z uložené verze, nebo důvod odmítnutí. */
    private function outcome(Result $result, bool $intoDraft, string $replaced): ToolOutcome
    {
        if (! $result->ok()) {
            $code = $result->data['code'] ?? null;

            return ToolOutcome::fromAction($result, $code === 'quote_closed' ? self::CLOSED : QuoteJob::NOT_DRAFTED.(string) $result->reason.(in_array($code, self::DISCOUNT_CODES, true) ? self::DISCOUNT_BLOCKS : ''));
        }
        $revisionId = $result->data['revision_id'] ?? null;
        $revision = QuoteRevision::query()->whereKey(is_string($revisionId) ? $revisionId : '')->firstOrFail();
        // Pořadí mezi položkami, jak je model poslal: řádky slev mezi ně nepatří.
        $estimated = array_map(fn (int $index): int => $index + 1, array_keys(array_filter($revision->items(), fn (array $line) => ($line['vat_estimated'] ?? false) === true)));
        $listed = SourcedResult::of(self::NAME, [
            'quote_id' => $revision->quote_id,
            'version' => $result->data['version'] ?? null,
            'revision_no' => $revision->revision_no,
            'valid_until' => $revision->valid_until,
            'payable_said' => $revision->spokenPayable(),
            'totals' => SpokenAmount::totals($revision->totals, $revision->currency),
            // Klíče řádků zapsané verze: s nimi jde nabídku dál upravovat a dát slevu na položku bez dalšího čtení (#2444).
            'lines' => array_map(fn (array $line): array => ['line_key' => $line['line_key'] ?? null, 'name' => $line['name'] ?? null], $revision->items()),
        ]);
        $vat = $estimated === [] ? '' : sprintf(self::ESTIMATED, implode(', ', $estimated));

        return new ToolOutcome($listed->text."\n\n".self::DRAFTED.($intoDraft ? self::INTO_DRAFT : '').$vat.$replaced, actionInvocationId: $result->invocationId);
    }

    /** `quote_id` z volání jako UUID malými písmeny, nebo `null`. */
    private static function quoteId(ToolCall $call): ?string
    {
        $id = $call->input['quote_id'] ?? null;

        return is_string($id) && Str::isUuid(trim($id)) ? strtolower(trim($id)) : null;
    }
}
