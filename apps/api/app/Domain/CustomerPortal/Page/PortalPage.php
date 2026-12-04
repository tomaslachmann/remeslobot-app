<?php

namespace App\Domain\CustomerPortal\Page;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\CustomerPortal\Appointments\JobAppointments;
use App\Domain\CustomerPortal\Documents\PortalDocuments;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Jobs\Job;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Support\Tenancy\CompanyContext;

/**
 * Co stránka portálu ukáže (ADR 0047): jméno řemeslníka jako na výloze, název zakázky odkazu, její
 * termíny ({@see JobAppointments}, {@see PortalAppointment}, #35), odeslané nabídky s obsahem, dotazem
 * a přijetím ({@see PortalQuote}, #274), vystavené doklady s QR platbou a PDF ({@see PortalDocument}, #278) a podpis parťáka, který říká, že je AI (ADR 0033). Zakázka i firma
 * se berou jen z odkazu, nikdy ze vstupu, a čtou se pod RLS firmy odkazu. Nabídky se čtou pevným počtem
 * dotazů, ať jich zakázka má kolik chce.
 */
final readonly class PortalPage
{
    /**
     * @param  list<PortalAppointment>  $appointments
     * @param  list<PortalQuote>  $quotes  odeslané nabídky zakázky od nejstarší
     * @param  list<PortalDocument>  $documents  vystavené doklady zakázky od nejstaršího
     */
    public function __construct(
        public string $tradesmanName,
        public string $jobTitle,
        public array $appointments,
        public string $assistantSignature,
        public array $quotes = [],
        public array $documents = [],
    ) {}

    /** Stránka platného odkazu, nebo `null`, když zakázka nebo firma mezitím zmizela. */
    public static function of(PortalLink $link): ?self
    {
        return CompanyContext::run($link->company_id, function () use ($link): ?self {
            $job = Job::query()->find($link->job_id);
            $company = Company::query()->find($link->company_id);
            if ($job === null || $company === null) {
                return null;
            }
            $slots = app(AlternativeSlots::class);
            $appointments = array_map(fn (Appointment $appointment) => PortalAppointment::of($appointment, $company->timezone, $slots), JobAppointments::shown($job->id));

            return new self(PublicStorefront::of($company)->name, $job->title, $appointments, AiDisclosure::text(app(CustomerPersonas::class)->of($company->id)), self::quotes($link, $company), PortalDocuments::page($link, $company));
        });
    }

    /** @return list<PortalQuote> */
    private static function quotes(PortalLink $link, Company $company): array
    {
        $ids = SentQuotes::ofJob($link->job_id);
        $quotes = Quote::query()->whereKey($ids)->get()->keyBy('id');
        $revisions = SentQuotes::latestOf($ids);
        $lines = QuoteRevision::linesOf(array_values(array_map(fn (QuoteRevision $revision) => $revision->id, $revisions)));
        $today = $company->today();

        return array_values(array_filter(array_map(function (string $id) use ($quotes, $revisions, $lines, $today): ?PortalQuote {
            $quote = $quotes->get($id);
            $revision = $revisions[$id] ?? null;

            return $quote instanceof Quote && $revision !== null
                ? PortalQuote::of($quote, $revision, $lines[$revision->id] ?? [], $today)
                : null;
        }, $ids)));
    }
}
