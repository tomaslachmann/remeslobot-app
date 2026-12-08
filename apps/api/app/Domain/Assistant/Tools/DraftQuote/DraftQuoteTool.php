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
use App\Domain\Assistant\Tools\ProposeInvoice\SaidInvoiceLines;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Jobs\Job;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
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
 * Nic neodchází zákazníkovi: odeslání nabídky je karta „Poslat nabídku?“ (#1531). Ceny bere z ceníku v okamžiku volání,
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
        .'Až budeš tuhle nabídku upravovat, pošli její quote_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ESTIMATED = ' Sazba DPH u položek %s je jen odhad výchozí sazbou firmy. Zeptej se řemeslníka na sazbu a pošli draft_quote znovu s quote_id, všemi položkami a u těchto s vat_code.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Založí z toho, co řemeslník řekl, koncept cenové nabídky k zakázce, nebo jeho nabídku upraví. Zákazníkovi nic neodejde. '
        .'Novou nabídku: pošli job_id zakázky; když ho nemáš, pošli jméno zákazníka v name (nebo jeho person_id) a nástroj vezme jeho jedinou otevřenou zakázku, jinak ti řekne, na co se zeptat. Zakázku kvůli nabídce nezakládej. '
        .'Úpravu (jiná cena, položka navíc nebo pryč): pošli quote_id nabídky z výsledku tohoto nástroje; bez quote_id vznikne nová nabídka. '
        .'Seznam položek je vždy úplný a nahradí položky nabídky, takže pošli všechny položky, které v ní mají být, i ty dřívější. '
        .'U položky z ceníku pošli price_list_item_id z výsledku hledání; jednotku a cenu jen tehdy, když je řemeslník řekl. '
        .'U ostatních položek pošli jednotku a cenu za jednotku, jak je řekl; cenu za celou práci pošli s jednotkou lump_sum a množstvím 1. '
        .'Sazbu DPH pošli, jen když ji řekl. Nic nedopočítávej a nedomýšlej; když cenu nebo jednotku neřekl, zeptej se ho. '
        .'valid_days je, na kolik dní nabídka platí, jak to řekl řemeslník nebo jak plyne z dohody o platnosti nabídek; když to nevíš, pošli null a nástroj ti řekne, co dál. U úpravy null platnost nechá. '
        .'Částku nabídky ti vrátí nástroj; řekni ji tak, jak je.';

    public function __construct(private Actions $actions) {}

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
                'lines' => ['type' => 'array', 'description' => 'Všechny položky nabídky v pořadí.', 'items' => SaidInvoiceLines::schema()],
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
        if ($quote === null) {
            return JobPerson::ofJob($call, $turn);
        }

        return CompanyContext::run($turn->companyId, fn (): ?string => Job::query()->find(Quote::query()->find($quote)?->job_id)?->customer_person_id);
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
     * Nová nabídka nebo nová verze s částkou z kódu, nebo proč nevznikla. Obnovený tah zapíše jen jednou (klíč z volání)
     * a řekne totéž, co původní.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $company = $run->turn->companyId;
        $prepared = CompanyContext::run($company, fn () => $this->prepare($call, $run));
        if ($prepared instanceof ToolOutcome) {
            return $prepared;
        }
        [$command, $priced] = $prepared;
        $result = $this->actions->run($run->actor(), $command, "{$run->idempotencyKey}:quote");

        return CompanyContext::run($company, fn () => $this->outcome($result, $priced));
    }

    /**
     * Příkaz zápisu s oceněnými položkami, nebo rada modelu: nabídka z `quote_id`, jinak zakázka, položky a platnost.
     *
     * @return array{0: CreateQuote|EditQuote, 1: DraftLines}|ToolOutcome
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
        try {
            $prices = CompanyPrices::current([]);
            $priced = DraftLines::priced(SaidInvoiceLines::from($call->input['lines'] ?? null), $prices, $prices->taxableDate, PaymentMethod::Cashless);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(QuoteJob::NOT_DRAFTED.$rejection->getMessage());
        }
        $validUntil = QuoteValidity::of($call->input['valid_days'] ?? null, $prices->taxableDate, $job, $quote?->latestRevision(), $run->turn->startedAt);
        if ($validUntil instanceof ToolOutcome) {
            return $validUntil;
        }
        $content = $priced->quoteContent($validUntil);

        return [$quote === null ? new CreateQuote($job->id, $content) : new EditQuote($quote->id, $quote->version, $content), $priced];
    }

    /** Výsledek zápisu pro model: nabídka, verze a součty z uložené verze, nebo důvod odmítnutí. */
    private function outcome(Result $result, DraftLines $priced): ToolOutcome
    {
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, ($result->data['code'] ?? null) === 'quote_closed' ? self::CLOSED : QuoteJob::NOT_DRAFTED.(string) $result->reason);
        }
        $revisionId = $result->data['revision_id'] ?? null;
        $revision = QuoteRevision::query()->whereKey(is_string($revisionId) ? $revisionId : '')->firstOrFail();
        $totals = $revision->totals;
        $estimated = array_keys(array_filter($priced->lines, fn (DraftLine $line) => $line->vatEstimated));
        $listed = SourcedResult::of(self::NAME, [
            'quote_id' => $revision->quote_id,
            'version' => $result->data['version'] ?? null,
            'revision_no' => $revision->revision_no,
            'valid_until' => $revision->valid_until,
            'payable_said' => $revision->spokenPayable(),
            'totals' => ['base' => $totals['base'] ?? null, 'vat' => $totals['vat'] ?? null, 'total' => $totals['total'] ?? null, 'payable' => $totals['payable'] ?? null],
        ]);
        $vat = $estimated === [] ? '' : sprintf(self::ESTIMATED, implode(', ', array_map(fn (int $index) => (string) ($index + 1), $estimated)));

        return new ToolOutcome($listed->text."\n\n".self::DRAFTED.$vat, actionInvocationId: $result->invocationId);
    }

    /** `quote_id` z volání jako UUID malými písmeny, nebo `null`. */
    private static function quoteId(ToolCall $call): ?string
    {
        $id = $call->input['quote_id'] ?? null;

        return is_string($id) && Str::isUuid(trim($id)) ? strtolower(trim($id)) : null;
    }
}
