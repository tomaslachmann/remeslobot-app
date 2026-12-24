<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\JobOrCustomer;
use App\Domain\Assistant\Tools\ProposeCreditNote\ProposeCreditNoteTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use Illuminate\Support\Str;

/**
 * Koncept faktury, který `propose_invoice` upravuje (#1509, UC-3 story #51): z `invoice_id` a `version`, které Bára má
 * z výsledku nástroje ({@see InvoiceDraftFacts}). Bez `invoice_id` nic neurčuje a koncept vybere {@see InvoiceJob}
 * jako dosud. Vystavenou fakturu nástroj nemění a pošle Báru na dobropis; koncept, který se od verze, kterou Bára
 * viděla, změnil (třeba úpravou na kartě, #1490), se nepřepíše: Bára dostane jeho aktuální položky a zeptá se. Verze se
 * hlídá jen u položek: platební podmínky jsou na kartě, ne v konceptu. Zakázka nebo zákazník poslaní spolu s `invoice_id`
 * musí koncept určovat taky, jinak se nic nezapíše (review #1946 S2: staré `invoice_id` z paměti nástrojů u faktury
 * jinému zákazníkovi). Volá se ve firmě tahu (cizí doklad skryje RLS).
 */
final class InvoiceDraftTarget
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_FOUND = 'Nic se nezměnilo: fakturu s tímhle invoice_id ve firmě nenajdu. Mohla být zahozená; novou fakturu pošli bez invoice_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ISSUED = 'Nic se nezměnilo: faktura je už vystavená a vystavená faktura se neupravuje. Opravuje se dobropisem: řekni to řemeslníkovi a nabídni mu ho (nástroj '.ProposeCreditNoteTool::NAME.').';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string STALE = 'Nic se nezměnilo: koncept faktury se od verze, kterou máš, mezitím změnil (třeba ho řemeslník upravil na kartě). '
        .'Výše jsou jeho aktuální položky a verze. Řekni řemeslníkovi, jak koncept teď vypadá, a zeptej se, jestli úprava pořád platí; pak pošli úplný seznam položek s touhle verzí.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string VERSION_REQUIRED = 'Nic se nezměnilo: u úpravy faktury s invoice_id pošli i version z výsledku. '
        .'Výše jsou aktuální položky a verze konceptu; když tvoje úprava vychází z nich, pošli ji znovu s touhle verzí, jinak se řemeslníka zeptej.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string MISMATCH = 'Nic se nezměnilo: faktura s tímhle invoice_id nepatří zakázce ani zákazníkovi, které posíláš v job_id, name nebo person_id. '
        .'Když upravuješ tuhle fakturu, pošli invoice_id bez nich; když řemeslník myslí fakturu jiné zakázky nebo jiného zákazníka, pošli ji bez invoice_id. Když to z jeho slov nepoznáš, zeptej se ho.';

    /** Koncept z `invoice_id`, `null` bez něj, jinak výsledek pro model, proč se nic nezměnilo. */
    public static function of(ToolCall $call): Document|ToolOutcome|null
    {
        if (! self::targets($call)) {
            return null;
        }
        $document = self::given($call);
        if ($document === null) {
            return ToolOutcome::error(self::NOT_FOUND);
        }
        if ($document->state !== Document::DRAFT) {
            return ToolOutcome::error(self::ISSUED);
        }
        // Koncept vymazaného zákazníka (#297) už vystavit nejde: Bára nedostane jeho položky ani radu poslat ho znovu.
        if (ErasedCustomerDocuments::includes($document)) {
            return ToolOutcome::error(InvoiceJob::ERASED);
        }
        if (($call->input['lines'] ?? null) === null) {
            return $document;
        }
        $version = $call->input['version'] ?? null;

        return match (true) {
            ! is_int($version) => self::current($document, self::VERSION_REQUIRED),
            $version !== $document->version => self::stale($document),
            default => $document,
        };
    }

    /** Faktura firmy tahu z `invoice_id` v jakémkoli stavu, nebo `null` (bez `invoice_id`, neplatné nebo cizí ID). */
    public static function given(ToolCall $call): ?Document
    {
        $given = $call->input['invoice_id'] ?? null;
        $id = is_string($given) ? strtolower(trim($given)) : '';

        return Str::isUuid($id) ? Document::query()->where('doc_type', InvoiceType::NAME)->find($id) : null;
    }

    /**
     * Komu koncept patří: zakázka, nebo člověk faktury bez zakázky (ADR 0002). Neprázdné `job_id`, `name` nebo `person_id`
     * ve volání musí určit tutéž zakázku, nebo zákazníka konceptu ({@see JobOrCustomer}); jinak {@see MISMATCH}.
     */
    public static function owner(Document $draft, ToolCall $call, AssistantTurn $turn): Job|Person|ToolOutcome
    {
        $owner = $draft->job_id !== null ? Job::query()->findOrFail($draft->job_id) : Person::query()->findOrFail($draft->person_id);

        return self::named($call, $turn, $draft->job_id, DocumentCustomer::of($draft), self::MISMATCH) ?? $owner;
    }

    /**
     * Proč neprázdné `job_id`, `name` nebo `person_id` ve volání neurčí zakázku `$jobId`, nebo zákazníka `$customerId`
     * ({@see JobOrCustomer}), nebo `null`, když určí (i bez nich). Jménu víc lidí není nesoulad: Bára dostane kandidáty
     * a radu jako u nové faktury (review #2032 L4). Sdílí úprava faktury z `invoice_id` a faktura z nabídky ({@see QuoteInvoice}).
     */
    public static function named(ToolCall $call, AssistantTurn $turn, ?string $jobId, string $customerId, string $mismatch): ?ToolOutcome
    {
        $named = array_filter([$call->input['job_id'] ?? null, $call->input['name'] ?? null, $call->input['person_id'] ?? null], fn (mixed $given) => is_string($given) && trim($given) !== '');
        if ($named === []) {
            return null;
        }
        $given = JobOrCustomer::of($call, $turn, ProposeInvoiceTool::NAME, $mismatch, InvoiceJob::AFTER_CANDIDATES);
        $same = ($given instanceof Job && $given->id === $jobId) || ($given instanceof Person && $given->id === $customerId);

        return match (true) {
            $same => null,
            $given instanceof ToolOutcome => $given,
            default => ToolOutcome::error($mismatch),
        };
    }

    /** Aktuální položky a verze konceptu s {@see STALE}: koncept se mezitím změnil a nic se nezapsalo. */
    public static function stale(Document $draft): ToolOutcome
    {
        return self::current($draft, self::STALE);
    }

    /** Volání upravuje fakturu z výsledku: nese neprázdné `invoice_id`. */
    private static function targets(ToolCall $call): bool
    {
        $given = $call->input['invoice_id'] ?? null;

        return is_string($given) && trim($given) !== '';
    }

    /** Aktuální položky a verze konceptu s pokynem `$then`; nic se nezapsalo. */
    private static function current(Document $draft, string $then): ToolOutcome
    {
        return new ToolOutcome(InvoiceDraftFacts::of($draft)."\n\n".$then);
    }
}
