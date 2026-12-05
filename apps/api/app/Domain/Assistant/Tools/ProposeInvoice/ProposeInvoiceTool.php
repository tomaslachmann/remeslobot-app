<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\ReviseInvoiceDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Proposal;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;

/**
 * Faktura z věty řemeslníka `propose_invoice` (#1506, UC-1 story #51): psaná i hlasem řečená věta je zpráva v rozhovoru,
 * jedna cesta. Model pošle zakázku (nebo zákazníka) a položky jako strukturovaná data; kód zakázku ověří
 * ({@see InvoiceJob}; stav ani předchozí faktury nerozhodují), převede položky ({@see SaidInvoiceLines}), založí koncept faktury (`CreateDocumentDraft`), nebo
 * použije čekající koncept zakázky, zapíše do něj úplný seznam položek (`ReviseInvoiceDraft`, částky jen
 * `DocumentTotals`) a založí kartu k vystavení ({@see InvoiceCards}). Bára řekne částku z výsledku a u další
 * faktury na zakázku i jednou větou, co už je vyfakturováno ({@see JobInvoiced}). Nic se
 * nevystaví ani neodejde: vystaví až řemeslník souhlasem s podpisem na kartě.
 *
 * Dokud vystavení něco brání, karta nevznikne a koncept zůstane ({@see InvoiceCards}; zakladatel 4. 12. 2026 ze živého
 * zkoušení). Když to řemeslník doplní, Bára zavolá nástroj znovu: položky beze změny verzi konceptu neposunou, karta
 * vznikne nad týmž konceptem, nová karta s jiným náhledem starou nahradí a stejná karta podruhé nevznikne
 * ({@see CommandCards}). Úplný seznam položek je i tvar úpravy větou (#1509).
 *
 * Třída nástroje je založení konceptu (volné za uživatele, jako `propose_credit_note`): koncept nic neposílá. Jen
 * v režimu řemeslník; vlastníka od člena nástroj nerozlišuje.
 */
final readonly class ProposeInvoiceTool implements TurnTool
{
    public const string NAME = 'propose_invoice';

    private const string FAILED = 'Karta faktury nešla založit';

    /**
     * TODO(#746): změna textu pro model bez evalu. TODO(#1659): s fakturou na kontakt větu o zákazníkovi bez zakázky změnit.
     * TODO(#277): s odesláním faktury zákazníkovi větu o posílání změnit (s `InvoiceCards::AMOUNT`).
     * TODO(#47): s nástrojem na cenovou nabídku větu o nabídce nahradit odkazem na něj.
     */
    private const string DESCRIPTION = 'Založí z toho, co řemeslník řekl, koncept faktury zakázky, a když fakturu jde vystavit, i kartu k vystavení, kterou řemeslník schválí. '
        .'Faktura není cenová nabídka: nabídku zatím připravit neumíš. Když chce nabídku, řekni mu to na rovinu a jen se zeptej, jestli chce místo ní fakturu; tenhle nástroj volej, až řekne, že ano. '
        .'Zakázka může mít víc faktur a stav zakázky nerozhoduje: fakturovat jde i hotovou, starou nebo zrušenou zakázku. '
        .'Pošli job_id zakázky; když ho nemáš, pošli jméno zákazníka v name (nebo jeho person_id) a nástroj vezme jeho jedinou zakázku, jinak ti řekne, na co se zeptat. '
        .'Fakturu bez zakázky zatím vystavit neumíš: když zákazník žádnou zakázku nemá, řekni to řemeslníkovi na rovinu a zakázku kvůli faktuře nezakládej. '
        .'Seznam položek je vždy úplný: čeká-li u zakázky koncept, nahradí všechny jeho položky a nová karta nahradí starou, takže pošli všechny položky, které mají na faktuře být, i ty dřívější. '
        .'U položky z ceníku pošli price_list_item_id z výsledku hledání; jednotku a cenu jen tehdy, když je řemeslník řekl. '
        .'U ostatních položek pošli jednotku a cenu za jednotku, jak je řekl; cenu za celou práci pošli s jednotkou lump_sum a množstvím 1. '
        .'Sazbu DPH pošli, jen když ji řekl. Nic nedopočítávej a nedomýšlej; když cenu nebo jednotku neřekl, zeptej se ho. '
        .'Částku faktury ti vrátí nástroj; řekni ji tak, jak je. Faktura se nevystaví, dokud ji řemeslník na kartě neschválí; poslat ji zákazníkovi zatím neumíš. '
        .'Když vystavení něco brání (účet, údaje firmy nebo zákazníka, sazba), uloží se jen koncept a karta nevznikne: výsledek ti řekne, co chybí a čím to doplnit. '
        .'Až to řemeslník doplní, zavolej propose_invoice znovu se stejnými položkami a karta vznikne nad týmž konceptem.';

    public function __construct(private Actions $actions, private CommandCards $cards, private InvoiceCards $invoiceCards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $nullable = fn (string $type, string $description) => ['type' => [$type, 'null'], 'description' => $description];
        $line = [
            'name' => ['type' => 'string', 'description' => 'Název položky na faktuře, jak ho řekl řemeslník.'],
            'quantity' => ['type' => 'string', 'description' => 'Množství jako desetinné číslo v textu, s tečkou.'],
            'unit' => ['type' => ['string', 'null'], 'enum' => [...Unit::values(), null], 'description' => 'Jednotka; u položky z ceníku null, pokud řemeslník neřekl jinou.'],
            'unit_price' => $nullable('integer', 'Cena za jednotku v haléřích (100 Kč = 10000), jak ji řekl řemeslník; u položky z ceníku bez řečené ceny null.'),
            'price_list_item_id' => $nullable('string', 'ID nebo adresa položky ceníku (price_list/…) z výsledku hledání; jinak null.'),
            'vat_code' => ['type' => ['string', 'null'], 'enum' => ['standard', 'reduced', null], 'description' => 'Sazba DPH, jen když ji řemeslník řekl (standard = základní, reduced = snížená); jinak null.'],
        ];

        return new Tool(self::NAME, self::DESCRIPTION, (string) json_encode([
            'type' => 'object',
            'properties' => [
                'job_id' => $nullable('string', 'ID zakázky z kontextu nebo z výsledku hledání; null, když znáš jen zákazníka.'),
                'name' => $nullable('string', 'Jméno zákazníka v 1. pádě, když job_id nemáš; jinak null.'),
                'person_id' => $nullable('string', 'ID nebo adresa zákazníka (people/…) z předchozího výsledku, když jménu odpovídalo víc lidí; jinak null.'),
                'lines' => ['type' => 'array', 'description' => 'Všechny položky faktury v pořadí.', 'items' => [
                    'type' => 'object', 'properties' => $line, 'required' => array_keys($line), 'additionalProperties' => false,
                ]],
            ],
            'required' => ['job_id', 'name', 'person_id', 'lines'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function riskType(): string
    {
        return CreateDocumentDraft::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::ofJob($call, $turn);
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
     * Karta faktury s částkou z kódu, nebo proč nevznikla. Obnovený tah se nejdřív zeptá, jestli karta už vznikla:
     * koncept mezitím vystavený by jinak vedl k novému. Koncept založí jen jednou a položky zapíše jen jednou (klíče
     * z volání). Obnovený tah řekne tutéž částku, důvody i větu o vyfakturovaném; výčet položek nahrazených z čekajícího
     * konceptu ne, ten se dá říct jen při zápisu.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $company = $run->turn->companyId;
        $restored = $this->cards->raised($run, self::FAILED);
        if ($restored !== null) {
            $draft = $restored->proposalId === null ? null : CompanyContext::run($company, fn () => Document::query()->find(data_get(Proposal::query()->find($restored->proposalId)?->payload, 'command.input.document_id')));

            return $draft instanceof Document ? $this->card($call, $run, $draft, '') : $restored;
        }
        $job = CompanyContext::run($company, fn () => InvoiceJob::of($call, $run->turn));
        if ($job instanceof ToolOutcome) {
            return $job;
        }
        try {
            $lines = CompanyContext::run($company, fn () => SaidInvoiceLines::from($call->input['lines'] ?? null));
        } catch (Rejection $rejection) {
            return ToolOutcome::error(InvoiceJob::NOT_PROPOSED.$rejection->getMessage());
        }
        $draft = $this->draft($job, $run);
        if ($draft instanceof ToolOutcome) {
            return $draft;
        }
        $replaced = $this->revise($draft, $lines, $run);

        return $replaced instanceof ToolOutcome ? $replaced : $this->card($call, $run, $draft, $replaced);
    }

    /** Karta nad konceptem s větou o vyfakturovaném na zakázce (bez konceptu samého) a o nahrazených položkách. */
    private function card(ToolCall $call, ToolRun $run, Document $draft, string $replaced): ToolOutcome
    {
        $outcome = $this->invoiceCards->raise($call, $run, $draft->id);
        if ($outcome->isError) {
            return $outcome;
        }
        $invoiced = CompanyContext::run($run->turn->companyId, fn () => JobInvoiced::sentence(Job::query()->findOrFail($draft->job_id), except: $draft->id));

        return $outcome->saying($outcome->text.$invoiced.$replaced);
    }

    /** Čekající koncept faktury zakázky, nebo nově založený (klíč z volání, takže obnovený tah nezaloží druhý). */
    private function draft(Job $job, ToolRun $run): Document|ToolOutcome
    {
        $existing = CompanyContext::run($run->turn->companyId, fn () => InvoiceJob::draft($job));
        if ($existing !== null) {
            return $existing;
        }
        $created = $this->actions->run($run->actor(), new CreateDocumentDraft($job->id, InvoiceType::NAME), "{$run->idempotencyKey}:draft");
        $id = $created->data['document_id'] ?? null;
        if (! $created->ok() || ! is_string($id)) {
            return ToolOutcome::fromAction($created, InvoiceJob::NOT_PROPOSED.(string) $created->reason);
        }

        return CompanyContext::run($run->turn->companyId, fn () => Document::query()->findOrFail($id));
    }

    /**
     * Zapíše úplný seznam položek do konceptu; stejné položky verzi neposunou (karta nad nimi se nemění). Vrátí větu
     * o položkách, které koncept měl a nový seznam nemá ({@see ReplacedLines}), nebo proč zápis neprošel.
     *
     * @param  non-empty-list<DraftLine>  $lines
     */
    private function revise(Document $draft, array $lines, ToolRun $run): string|ToolOutcome
    {
        $before = CompanyContext::run($run->turn->companyId, fn () => DraftLines::of($draft));
        if (count($before) === count($lines) && array_filter(array_map(fn (DraftLine $line, DraftLine $old) => $line->changedFields($old), $lines, $before)) === []) {
            return '';
        }
        $result = $this->actions->run($run->actor(), new ReviseInvoiceDraft($draft->id, $draft->version, $lines), "{$run->idempotencyKey}:lines");
        $line = $result->data['line'] ?? null;

        return $result->ok() ? ReplacedLines::sentence($before, $lines) : ToolOutcome::fromAction($result, InvoiceJob::NOT_PROPOSED.(is_int($line) ? "položka {$line}: " : '').(string) $result->reason);
    }
}
