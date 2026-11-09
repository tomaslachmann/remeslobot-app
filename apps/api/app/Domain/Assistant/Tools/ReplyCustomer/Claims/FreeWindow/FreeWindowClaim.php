<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Booking\FreeWindow;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\OffersTime;
use App\Domain\Assistant\Worker\TurnWorker;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobLookup;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Tvrzení `free_window` (#711): Bára zákazníkovi řekne okno z `list_free_slots` celé („ve středu
 * 18. listopadu od 8:00 do 16:00“), nebo čas v něm. Den a hodinu do věty doplní kód, v pásmu firmy.
 *
 * Oporu dá jen okno z výsledku `list_free_slots` téhle firmy a tohoto řemeslníka ({@see FreeWindow}), které je
 * v kalendáři pořád volné a v budoucnu: stejná otázka jako u času, který Bára už nabídla (zakladatel
 * 8. 11. 2026: „Dokud je volný (Recommended)“). Čas se ověří i s délkou zaměření; bez ní (práce) musí
 * být volno až do konce okna. Výsledek nic neříká o tom, co je v kalendáři obsazené a čím. Když okno
 * platí a jen čas se do něj nevejde, dostane Bára další pokus (rozhodnutí manažera z review #728);
 * neplatné, cizí nebo obsazené okno končí předáním jako u `slot`. Čas, který obsadilo podržení téhož
 * zákazníka, není cizí: Bára ho právě podržela a čeká na řemeslníka, takže jako u tvrzení `appointment`
 * dostane další pokus s radou, ať řekne, že to ověří (#812).
 *
 * Kalendář se bere z kontejneru až při ověření: modul žije v katalogu nástrojů celý běh workeru a svátky
 * jsou scoped služba, která by se mezi joby nesměla podržet.
 *
 * Třída rizika a konec tahu bez opory jako u `slot`: zakladatel 7. 11. 2026: „Bez ceny a termínu sama
 * (Recommended)“, bez povolení jde odpověď na kartu, dokud není #58.
 */
final readonly class FreeWindowClaim implements ClaimKind, ConfirmUntilGranted, GuidesRetry, OffersTime
{
    public const string NAME = 'free_window';

    private const string DOES_NOT_FIT = 'Tenhle čas se do okna nevejde, nic neodešlo. Podívej se přes list_free_slots znovu a řekni čas, který se do okna vejde celý, nebo celé okno.';

    private const string UNREADABLE_TIME = 'Čas napiš v ISO 8601 s posunem, třeba 2026-11-18T09:00:00+01:00, jinak ho neumíš ověřit. Nic neodešlo.';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            'window_id' => ['type' => 'string', 'description' => 'id okna z výsledku list_free_slots (windows), které zákazníkovi říkáš.'],
            'starts_at' => ['type' => ['string', 'null'], 'description' => 'Začátek času v tomhle okně, když zákazníkovi nabízíš konkrétní čas (ISO 8601 s posunem, např. 2026-11-18T09:00:00+01:00); null, když říkáš celé okno. Do okna se musí vejít celý čas podle minutes z list_free_slots. Místo dne a hodiny dej do textu {claim:n}: doplní se samy i s předložkou, třeba „ve středu 18. listopadu v 9:00“, u celého okna „ve středu 18. listopadu od 8:00 do 16:00“.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $window = $this->window($claim);
        $during = $window === null ? null : self::during($window, $claim['starts_at'] ?? null);

        return $window !== null && $during !== null && app(AlternativeSlots::class)->stillFree($window->workerUserId, $during, CarbonImmutable::now())
            ? ['id' => $window->id, ...IsoTimeRange::toFieldsIn($during, Company::current()->timezone)]
            : null;
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $window = $this->window($claim);
        $during = $window === null ? null : self::during($window, $claim['starts_at'] ?? null);
        if ($during === null) {
            return null;
        }
        $timezone = Company::current()->timezone;

        return ($claim['starts_at'] ?? null) === null ? SpokenTime::between($during, $timezone) : SpokenTime::on($during->start, $timezone);
    }

    public function offeredTimes(array $claim, ScriptContent $script): array
    {
        $window = $this->window($claim);
        $during = $window === null ? null : self::during($window, $claim['starts_at'] ?? null);

        return $window === null || $during === null ? [] : [['worker_user_id' => $window->workerUserId, 'kind' => $window->kind, 'during' => $during]];
    }

    public function retryAdvice(array $claim, ScriptContent $script): ?string
    {
        $window = $this->window($claim);
        if ($window === null) {
            return null;
        }
        $startsAt = $claim['starts_at'] ?? null;
        $during = self::during($window, $startsAt);
        if ($during === null) {
            return IsoTimeRange::instant($startsAt) === null ? self::UNREADABLE_TIME : self::DOES_NOT_FIT;
        }

        return $this->heldForCustomer($window, $during, $script) ? AppointmentClaim::AWAITING_TRADESMAN : null;
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function endsTurnWithoutSupport(): bool
    {
        return true;
    }

    /**
     * Okno z `id` tvrzení: jen okno této firmy a jejího řemeslníka; kalendář se tu neptá ({@see support()}).
     *
     * @param  array<string, mixed>  $claim
     */
    private function window(array $claim): ?FreeWindow
    {
        $id = $claim['window_id'] ?? null;
        $worker = TurnWorker::userId();

        return is_string($id) && $worker !== null ? FreeWindow::fromId($id, Company::current()->id, $worker) : null;
    }

    /** Překrývá se čas s termínem tohoto zákazníka, který čeká na řemeslníka? Cizí podržení se nepočítá. */
    private function heldForCustomer(FreeWindow $window, TimeRange $during, ScriptContent $script): bool
    {
        $person = $script->personId;
        if ($person === null) {
            return false;
        }
        $held = app(StoredAppointments::class)->heldIn($window->workerUserId, [$during], []);

        return Appointment::query()->whereKey($held)->get()->contains(fn (Appointment $appointment): bool => app(JobLookup::class)->ofPerson($person, $appointment->job_id) !== null);
    }

    /** Celé okno, nebo čas od `$startsAt`, který se do okna vejde; `null` = nevejde. */
    private static function during(FreeWindow $window, mixed $startsAt): ?TimeRange
    {
        if ($startsAt === null) {
            return $window->during;
        }
        $start = IsoTimeRange::instant($startsAt);
        if ($start === null || $start >= $window->during->end) {
            return null;
        }
        $during = new TimeRange($start, $window->minutes === null ? $window->during->end : $start->addMinutes($window->minutes));

        return $window->during->contains($during) ? $during : null;
    }
}
