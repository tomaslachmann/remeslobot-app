<?php

namespace App\Domain\CustomerPortal\Page;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\CustomerPortal\Appointments\JobAppointments;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\Jobs\Job;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\SentQuotes;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;

/**
 * Co stránka portálu ukáže (ADR 0047): jméno řemeslníka jako na výloze, název zakázky odkazu, její
 * termíny ({@see JobAppointments}, {@see PortalAppointment}, #35), odeslané nabídky, ke kterým se jde zeptat
 * („Mám dotaz“, #274), a podpis parťáka, který říká, že je AI (ADR 0033). Zakázka i firma se berou jen
 * z odkazu, nikdy ze vstupu, a čtou se pod RLS firmy odkazu.
 *
 * TODO(#274): obsah nabídky (poslední odeslaná verze) a „Přijímám“ přidá část C; teď je u nabídky jen dotaz.
 *
 * @phpstan-type Question array{quote_id: string, key: string}
 */
final readonly class PortalPage
{
    /**
     * @param  list<PortalAppointment>  $appointments
     * @param  list<Question>  $questions  odeslané nabídky zakázky, ke kterým jde poslat dotaz; každý formulář má vlastní klíč
     */
    public function __construct(
        public string $tradesmanName,
        public string $jobTitle,
        public array $appointments,
        public string $assistantSignature,
        public array $questions = [],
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

            $sent = Quote::query()->where('job_id', $job->id)->orderBy('created_at')->get()
                ->filter(fn (Quote $quote) => SentQuotes::latest($quote->id) !== null);
            $questions = array_values($sent->map(fn (Quote $quote) => ['quote_id' => $quote->id, 'key' => (string) Str::uuid7()])->all());

            return new self(PublicStorefront::of($company)->name, $job->title, $appointments, AiDisclosure::text(app(CustomerPersonas::class)->of($company->id)), $questions);
        });
    }
}
