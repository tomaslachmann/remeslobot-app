<?php

namespace App\Domain\CustomerPortal\Page;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\CustomerPortal\Appointments\JobAppointments;
use App\Domain\CustomerPortal\Documents\PortalDocuments;
use App\Domain\CustomerPortal\Handovers\PortalHandovers;
use App\Domain\CustomerPortal\Papers\PortalPapers;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Jobs\Job;
use App\Domain\Quotes\Pdf\RenderedQuotePdf;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Support\Tenancy\CompanyContext;

/**
 * Co stránka portálu ukáže (ADR 0047): jméno řemeslníka jako na výloze, název zakázky odkazu, její
 * termíny ({@see JobAppointments}, {@see PortalAppointment}, #35), odeslané nabídky s obsahem, dotazem
 * a přijetím ({@see PortalQuote}, #274), vystavené doklady s QR platbou a PDF ({@see PortalDocument}, #278), podepsané předávací protokoly s PDF ({@see PortalHandover}, #1579), odeslané dokumenty ({@see PortalPaper}, #2288) a podpis parťáka, který říká, že je AI (ADR 0033). Zakázka i firma
 * se berou jen z odkazu, nikdy ze vstupu, a čtou se pod RLS firmy odkazu. Nabídky se čtou pevným počtem
 * dotazů, ať jich zakázka má kolik chce. Odkaz na člověka (#1881) zakázku nemá: stránka je bez názvu zakázky, termínů,
 * nabídek a protokolů a ukáže jen jeho doklady a dokumenty bez zakázky.
 */
final readonly class PortalPage
{
    /**
     * @param  list<PortalAppointment>  $appointments
     * @param  list<PortalQuote>  $quotes  odeslané nabídky zakázky od nejstarší
     * @param  list<PortalDocument>  $documents  vystavené doklady odkazu od nejstaršího
     * @param  string|null  $jobTitle  název zakázky; `null` u odkazu na člověka
     * @param  list<PortalHandover>  $handovers  podepsané předávací protokoly zakázky od nejstaršího
     * @param  list<PortalPaper>  $papers  odeslané dokumenty odkazu od posledního
     */
    public function __construct(
        public string $tradesmanName,
        public ?string $jobTitle,
        public array $appointments,
        public string $assistantSignature,
        public array $quotes = [],
        public array $documents = [],
        public array $handovers = [],
        public array $papers = [],
    ) {}

    /** Stránka platného odkazu, nebo `null`, když zakázka odkazu nebo firma mezitím zmizela. */
    public static function of(PortalLink $link): ?self
    {
        return CompanyContext::run($link->company_id, function () use ($link): ?self {
            $company = Company::query()->find($link->company_id);
            if ($company === null) {
                return null;
            }
            $name = PublicStorefront::of($company)->name;
            $signature = AiDisclosure::text(app(CustomerPersonas::class)->of($company->id));
            $documents = PortalDocuments::page($link, $company);
            $papers = PortalPapers::page($link);

            return $link->withJob(
                fn (string $jobId): ?self => self::ofJob($jobId, $company, $name, $signature, $documents, $papers),
                fn (): self => new self($name, null, [], $signature, [], $documents, papers: $papers),
            );
        });
    }

    /**
     * Stránka odkazu zakázky `$jobId` s termíny, nabídkami a protokoly, nebo `null`, když zakázka mezitím zmizela.
     *
     * @param  list<PortalDocument>  $documents
     * @param  list<PortalPaper>  $papers
     */
    private static function ofJob(string $jobId, Company $company, string $name, string $signature, array $documents, array $papers): ?self
    {
        $job = Job::query()->find($jobId);
        if ($job === null) {
            return null;
        }
        $slots = app(AlternativeSlots::class);
        $appointments = array_map(fn (Appointment $appointment) => PortalAppointment::of($appointment, $company->timezone, $slots), JobAppointments::shown($job->id));

        return new self($name, $job->title, $appointments, $signature, self::quotes($job->id, $company), $documents, PortalHandovers::ofJob($job->id, $company), $papers);
    }

    /** @return list<PortalQuote> */
    private static function quotes(string $jobId, Company $company): array
    {
        $ids = SentQuotes::ofJob($jobId);
        $quotes = Quote::query()->whereKey($ids)->get()->keyBy('id');
        $revisions = SentQuotes::latestOf($ids);
        $lines = QuoteRevision::linesOf(array_values(array_map(fn (QuoteRevision $revision) => $revision->id, $revisions)));
        $rendered = RenderedQuotePdf::ready(array_values(array_map(fn (QuoteRevision $revision) => $revision->id, $revisions)));
        $newer = SentQuotes::withNewerVersion($ids);
        $today = $company->today();

        return array_values(array_filter(array_map(function (string $id) use ($quotes, $revisions, $lines, $rendered, $newer, $today): ?PortalQuote {
            $quote = $quotes->get($id);
            $revision = $revisions[$id] ?? null;

            return $quote instanceof Quote && $revision !== null
                ? PortalQuote::of($quote, $revision, $lines[$revision->id] ?? [], $today, in_array($revision->id, $rendered, true), in_array($id, $newer, true))
                : null;
        }, $ids)));
    }
}
