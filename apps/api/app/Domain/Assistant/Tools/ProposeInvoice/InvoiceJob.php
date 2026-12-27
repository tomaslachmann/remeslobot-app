<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\HeldMemoryRecall;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\JobOrCustomer;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Document;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Touched;
use App\Domain\People\Person;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;

/**
 * Komu faktura z volání `propose_invoice` (#1506) patří, zakázka, nebo člověk bez zakázky (ADR 0002, #1880), a její
 * čekající koncept. Stav zakázky nerozhoduje: faktura jde i na hotovou, starou, zrušenou nebo už fakturovanou zakázku
 * (zakladatel 27. 11. 2026, UC-11 až UC-14 story #51). Zakázku určí `job_id` (zakázka firmy tahu, cizí skryje RLS),
 * jinak zákazník (`name`, `person_id`, {@see PersonTargets::certain()}): jeho jediná zakázka se vezme bez ptání; má-li
 * jich víc, nic se nezaloží a Bára dostane nabídku otevřených a naposledy dokončených, ze které se zeptá (UC-15).
 * Zákazník bez zakázky dostane fakturu přímo na sebe; zakázku nástroj nezakládá. Že faktura k žádné zakázce nepatří,
 * pozná z řeči model a řekne to vstupem `without_job` (ADR 0041): faktura je pak na zákazníka, i když zakázky má.
 * Volá se ve firmě tahu.
 */
final class InvoiceJob
{
    public const string NOT_PROPOSED = 'Faktura nevznikla: ';

    /** Kolik naposledy dokončených zakázek nabídka nese vedle otevřených ({@see JobOrCustomer::OFFERED_OPEN}), ať to není celý archiv. */
    private const int OFFERED_COMPLETED = 3;

    /**
     * Zákazník faktury má vymazané osobní údaje (#297, zásady výmazu 24. 12. 2026): nová faktura by neměla odběratele,
     * takže nevznikne ani koncept. Výsledek je fakt, ne příkaz (zakladatel 24. 12. 2026, „Nabídnout nového zákazníka“):
     * co nejde a jaká cesta je, tedy nový zákazník z údajů, které řemeslník zadá znovu, a faktura bez zakázky. Údaje
     * vymazaného Bára z dřívějška nedoplňuje. TODO(#746): změna textu pro model bez evalu.
     */
    public const string ERASED = self::NOT_PROPOSED.'zákazník má vymazané osobní údaje a nová faktura na něj ani k jeho zakázce vystavit nejde, doklad by neměl odběratele. '
        .'Vystavit jde faktura bez zakázky na nového zákazníka: toho založíš, až řemeslník zadá údaje odběratele znovu. '
        .'Údaje vymazaného sama nedohledáváš ani nedoplňuješ z toho, co víš z dřívějška.';

    /** Faktura z nadiktovaných položek k zakázce s přijatou nabídkou se slevou ({@see self::undiscounted()}). TODO(#746): změna textu pro model bez evalu. */
    public const string UNDISCOUNTED = ' Zákazník k téhle zakázce přijal nabídku se slevou (quote_id: %s). Tahle faktura je z položek, jak je řekl řemeslník, a slevu z nabídky nenese; '
        .'řekni mu to. Má-li být faktura podle nabídky i se slevou, pošli propose_invoice s jejím quote_id a s lines null.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_JOB = self::NOT_PROPOSED.'zakázku ve firmě nenajdu. Pošli job_id zakázky, nebo jméno zákazníka v name.';

    /** `without_job: true` bez zákazníka (review #1906 L2). TODO(#746): změna textu pro model bez evalu. */
    public const string NO_CUSTOMER = self::NOT_PROPOSED.'s without_job true pošli zákazníka v name nebo person_id.';

    /**
     * Zakázka by se jen odvodila ze zákazníka, který má rozpracovanou fakturu bez zakázky (review #1906 S1): úprava
     * téže faktury bez `without_job` by jinak založila druhou fakturu u zakázky. TODO(#746): změna textu pro model bez evalu.
     */
    public const string PERSON_DRAFT_WAITING = 'Nic se nezaložilo ani nezměnilo: zákazník má rozpracovanou fakturu bez zakázky. '
        .'Jde-li o její úpravu, pošli propose_invoice znovu s without_job true. Má-li vzniknout jiná faktura k zakázce, pošli job_id té zakázky.';

    /** Faktura bez zakázky vedle rozpracované faktury k zakázce téhož zákazníka. TODO(#746): změna textu pro model bez evalu. */
    public const string JOB_DRAFT_WAITS = ' Rozpracovaná faktura k zakázce %s dál čeká beze změny.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string JOB_AND_WITHOUT_JOB = self::NOT_PROPOSED.'s without_job true pošli job_id null a zákazníka v name nebo person_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WHICH = 'Nic se nezaložilo: zákazník má víc zakázek. Zeptej se řemeslníka, kterou fakturuje, a nabídni mu zakázky z výpisu. '
        .'Když jmenuje starší zakázku, která ve výpisu není, najdi ji přes search_records. Pak pošli propose_invoice znovu s jejím job_id.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string AFTER_CANDIDATES = 'Nic se nezaložilo. Pošli propose_invoice znovu s person_id zákazníka, kterého řemeslník myslí; když to z jeho slov není jasné, zeptej se ho.';

    /** Zakázka, nebo zákazník faktury bez zakázky, z volání; jinak rada modelu. */
    public static function of(ToolCall $call, AssistantTurn $turn): Job|Person|ToolOutcome
    {
        $withoutJob = ($call->input['without_job'] ?? false) === true;
        $given = $call->input['job_id'] ?? null;
        if ($withoutJob && is_string($given) && trim($given) !== '') {
            return ToolOutcome::error(self::JOB_AND_WITHOUT_JOB);
        }
        $person = JobOrCustomer::of($call, $turn, ProposeInvoiceTool::NAME, $withoutJob ? self::NO_CUSTOMER : self::NO_JOB, self::AFTER_CANDIDATES);
        if (! $person instanceof Person || $withoutJob) {
            return $person;
        }
        $jobs = Job::query()->where('customer_person_id', $person->id)->orderBy('created_at')->orderBy('id')->get();
        // Zakázku model výslovně neposlal a zákazník má rozpracovanou fakturu bez zakázky: nic se nezaloží (review #1906 S1).
        if ($jobs->isNotEmpty() && self::draft($person) !== null) {
            return ToolOutcome::error(self::PERSON_DRAFT_WAITING);
        }

        return match ($jobs->count()) {
            0 => $person,
            1 => $jobs->firstOrFail(),
            default => self::offer(array_values($jobs->all())),
        };
    }

    /**
     * Věta za výsledek faktury z nadiktovaných položek k zakázce, jejíž přijatá nabídka má slevu, když koncept `$draft`
     * žádnou slevu nenese (#2563): fakturu řemeslník řekl po svém, Bára ale má vědět a říct, že sleva z nabídky v ní
     * není, a čím ji z nabídky převzít. Jinak nic.
     */
    public static function undiscounted(Document $draft): string
    {
        $jobId = $draft->job_id;
        if ($jobId === null || $draft->refresh()->discounts() !== []) {
            return '';
        }
        $discounted = array_keys(array_filter(SentQuotes::acceptedOfJob($jobId), fn (QuoteRevision $revision): bool => $revision->discounts !== []));

        return $discounted === [] ? '' : sprintf(self::UNDISCOUNTED, implode(', ', $discounted));
    }

    /** Zákazník faktury: zákazník zakázky, nebo člověk sám. */
    public static function customerId(Job|Person $owner): string
    {
        return $owner instanceof Job ? $owner->customer_person_id : $owner->id;
    }

    /** Založení nového konceptu faktury u zakázky, nebo na člověka bez zakázky. */
    public static function create(Job|Person $owner): CreateDocumentDraft
    {
        return $owner instanceof Job ? new CreateDocumentDraft($owner->id, InvoiceType::NAME) : CreateDocumentDraft::forPerson($owner->id, InvoiceType::NAME);
    }

    /**
     * Čekající koncept faktury zakázky, nebo člověka bez zakázky, který faktura použije, nebo `null`. Koncept po
     * odmítnuté kartě zůstává a další faktura z věty ho použije; je-li jich víc, nejstarší. Koncept zakázky zákazníka
     * faktura bez zakázky nepoužije a naopak.
     */
    public static function draft(Job|Person $owner): ?Document
    {
        $drafts = $owner instanceof Job ? Document::query()->where('job_id', $owner->id) : Document::query()->where('person_id', $owner->id)->whereNull('job_id');

        return $drafts->where('doc_type', InvoiceType::NAME)->where('state', Document::DRAFT)->orderBy('created_at')->orderBy('id')->first();
    }

    /**
     * Věta za kartou podle toho, komu koncept `$draft` patří: u zakázky co je na ní už vyfakturováno ({@see JobInvoiced}),
     * bez zakázky které rozpracované faktury zákazníka k zakázkám dál čekají (review #1906 S1). Jak poslat další úpravu,
     * říká koncept ve výsledku ({@see InvoiceDraftFacts}: s `invoice_id`, review #1946 L3), ne `without_job`.
     */
    public static function aside(Document $draft): string
    {
        if ($draft->job_id !== null) {
            return JobInvoiced::sentence(Job::query()->findOrFail($draft->job_id), except: $draft->id);
        }
        $drafted = Document::query()->select('job_id')->where('doc_type', InvoiceType::NAME)->where('state', Document::DRAFT);
        $waiting = Job::query()->where('customer_person_id', $draft->person_id)->whereIn('id', $drafted)->orderBy('created_at')->orderBy('id')->get()->map(fn (Job $job) => "„{$job->title}“")->all();

        return $waiting === [] ? '' : sprintf(self::JOB_DRAFT_WAITS, implode(', ', $waiting));
    }

    /** Výsledek `$told` nad konceptem `$draft` se týká i jeho zakázky: věta „už vyfakturováno“ je stav zakázky (#1717). Koncept bez zakázky ho nemění. */
    public static function touching(Document $draft, ToolOutcome $told): ToolOutcome
    {
        return is_string($draft->job_id) ? $told->touching(...$told->memory->touched, ...[HeldMemoryRecall::addressOf(new Touched(MemorySubject::Job, $draft->job_id))]) : $told;
    }

    /**
     * Nabídka pro otázku, kterou zakázku: otevřené od nejstarší a naposledy dokončené, obojí se stropem, a kolik
     * zakázek zákazník má celkem. Bez otevřených i dokončených (jen zrušené nebo ztracené) poslední zakázky.
     *
     * @param  list<Job>  $jobs  všechny zakázky zákazníka od nejstarší
     */
    private static function offer(array $jobs): ToolOutcome
    {
        $policy = app(JobStatusPolicy::class);
        $open = array_slice(array_values(array_filter($jobs, fn (Job $job) => ! $policy->isTerminal($job->status))), 0, JobOrCustomer::OFFERED_OPEN);
        $completed = array_slice(array_reverse(array_values(array_filter($jobs, fn (Job $job) => $job->status === JobStatus::Completed))), 0, self::OFFERED_COMPLETED);
        $offer = ['open_jobs' => array_map(CustomerJobs::facts(...), $open), 'recently_completed_jobs' => array_map(CustomerJobs::facts(...), $completed)];
        // Jen zrušené nebo ztracené zakázky: nabídka nesmí být prázdná, nabídnou se poslední bez ohledu na stav (review #1658 L5).
        if ($open === [] && $completed === []) {
            $offer = ['recent_jobs' => array_map(CustomerJobs::facts(...), array_slice(array_reverse($jobs), 0, self::OFFERED_COMPLETED))];
        }
        $listed = SourcedResult::of(ProposeInvoiceTool::NAME, [...$offer, 'all_jobs' => count($jobs)]);

        return $listed->saying($listed->text."\n\n".self::WHICH);
    }
}
