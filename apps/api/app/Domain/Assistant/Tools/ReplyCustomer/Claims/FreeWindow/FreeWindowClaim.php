<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Booking\FreeWindow;
use App\Domain\Appointments\Travel\ReachableTimes;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\OwnAppointmentAdvice;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\OffersTimes;
use App\Domain\Assistant\Worker\TurnWorker;
use App\Domain\Company\Company;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Tvrzení `free_window` (#711): Bára zákazníkovi řekne okno z `list_free_slots` celé („ve středu
 * 18. listopadu od 8:00 do 16:00“), nebo časy v něm („ve středu 18. listopadu v 8:00, v 10:00 nebo
 * ve 13:00“, #812). Den a hodiny do věty doplní kód, v pásmu firmy. Ověří se každý čas zvlášť;
 * když jeden neplatí, neodejde nic.
 *
 * Oporu dá jen okno z výsledku `list_free_slots` téhle firmy a tohoto řemeslníka ({@see FreeWindow}), které je
 * v kalendáři pořád volné a jde ho ještě podržet: stejná otázka jako u času, který Bára už nabídla
 * ({@see AlternativeSlots::stillFree()}). Čas se ověří i s délkou zaměření; bez ní (práce) musí
 * být volno až do konce okna. S cestou řemeslníka je okno spočítané z termínů kolem něj a z adresy zákazníka; když se
 * od vydání změnily, okno neplatí a Bára se podívá znovu ({@see ReachableTimes::stillReachable()}, #143). Výsledek nic neříká o tom, co je v kalendáři obsazené a čím. Když okno
 * platí a jen čas se do něj nevejde, dostane Bára další pokus (rozhodnutí manažera z review #728).
 * Neznámé, podvržené, cizí nebo mezitím obsazené okno tah nekončí: id může být z paměti nástrojů a
 * mezitím zastarat, proto Bára dostane radu podívat se přes `list_free_slots` znovu (#1668, pravidlo
 * průchodu nástroji z #1492). Rada o cizím okně ani o tom, co čas zabralo, nic neříká. Čas, který zabral
 * termín téhož zákazníka (podržený i domluvený), dostane radu z tvrzení `appointment` (#812,
 * {@see OwnAppointmentAdvice}). Předáním končí jen firma, kde není jasné, čí kalendář říct.
 *
 * Kalendář se bere z kontejneru až při ověření: modul žije v katalogu nástrojů celý běh workeru a svátky
 * jsou scoped služba, která by se mezi joby nesměla podržet.
 *
 * Třída rizika volná, jako u `slot` (#1789): odpověď, která tvrdí jen volné časy z kalendáře, odejde hned,
 * bez karty a bez oznámení řemeslníkovi. Rozhodnutí zakladatele 5. 12. 2026 (výběrem, doslova):
 * „Rovnou, bez karty (Doporučeno)“, s popisem „odpovědi s volnými časy z kalendáře odejdou hned. Cena,
 * sleva a sliby mimo kalendář jdou dál na kartu.“ Tvrzení nic nepodrží ani nedomluví; cena nebo termín
 * vedle něj pošlou odpověď na kartu svou třídou rizika a „mluvím jen já“ dál navrhne vždy.
 */
final readonly class FreeWindowClaim implements ClaimKind, Free, GuidesRetry, OffersTimes
{
    public const string NAME = 'free_window';

    private const string DOES_NOT_FIT = 'Tenhle čas se do okna nevejde, nic neodešlo. Podívej se přes list_free_slots znovu a řekni čas, který se do okna vejde celý, nebo celé okno.';

    public const string UNKNOWN = 'Tohle okno neznám nebo už neplatí, nic neodešlo. Aktuální volná okna zjisti přes list_free_slots a řekni čas z nich.';

    public const string TAKEN = 'Tenhle čas už volný není, nic neodešlo. Aktuální volná okna zjisti přes list_free_slots a řekni čas z nich.';

    /** Čas je volný, ale cesta řemeslníka se od nabídky změnila; „už volný není“ by nebyla pravda. */
    public const string TRAVEL_CHANGED = 'Tohle okno už neplatí, protože řemeslník ten den pojede jinak, než když jsi okno zjistila. Nic neodešlo. Aktuální volná okna zjisti přes list_free_slots a řekni čas z nich.';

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
            'starts_at' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Začátky časů v tomhle okně, které zákazníkovi nabízíš, jeden nebo víc (ISO 8601 s posunem, např. 2026-11-18T09:00:00+01:00); prázdný seznam, když říkáš celé okno. Do okna se musí vejít každý čas celý podle minutes z list_free_slots. Místo dne a hodin dej do textu jedno {claim:n}: doplní se samy i s předložkou, třeba „ve středu 18. listopadu v 9:00 nebo v 11:00“, u celého okna „ve středu 18. listopadu od 8:00 do 16:00“.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $window = $this->window($claim);
        $times = $window === null ? null : self::times($window, $claim['starts_at'] ?? null);
        if ($window === null || $times === null) {
            return null;
        }
        $now = CarbonImmutable::now();
        $places = $script->personId === null ? [null] : app(CustomerJobs::class)->placeIds($script->personId);
        if (! self::free($window, $times) || ! array_all($times, fn (TimeRange $during): bool => app(ReachableTimes::class)->stillReachable($window->workerUserId, $window->kind, $during, $window->basis, $places, $script->personId, $now))) {
            return null;
        }
        $timezone = Company::current()->timezone;

        return ['id' => $window->id, 'times' => array_map(fn (TimeRange $during): array => IsoTimeRange::toFieldsIn($during, $timezone), $times)];
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $window = $this->window($claim);
        $times = $window === null ? null : self::times($window, $claim['starts_at'] ?? null);
        if ($times === null) {
            return null;
        }
        $timezone = Company::current()->timezone;

        return self::starts($claim['starts_at'] ?? null) === []
            ? SpokenTime::between($times[0], $timezone)
            : SpokenTime::onSameDay(array_map(fn (TimeRange $during): CarbonImmutable => $during->start, $times), $timezone);
    }

    public function retryAdvice(array $claim, ScriptContent $script): ?string
    {
        if (TurnWorker::userId() === null) {
            return null;
        }
        $window = $this->window($claim);
        if ($window === null) {
            return self::UNKNOWN;
        }
        $startsAt = $claim['starts_at'] ?? null;
        $times = self::times($window, $startsAt);
        if ($times === null) {
            return array_any(self::starts($startsAt), fn (mixed $start): bool => IsoTimeRange::instant($start) === null) ? self::UNREADABLE_TIME : self::DOES_NOT_FIT;
        }
        foreach ($times as $during) {
            $advice = app(OwnAppointmentAdvice::class)->of($window->workerUserId, $during, $script);
            if ($advice !== null) {
                return $advice;
            }
        }

        return self::free($window, $times) ? self::TRAVEL_CHANGED : self::TAKEN;
    }

    /**
     * Jsou všechny časy v kalendáři pořád volné a jde je podržet?
     *
     * @param  list<TimeRange>  $times
     */
    private static function free(FreeWindow $window, array $times): bool
    {
        $slots = app(AlternativeSlots::class);
        $now = CarbonImmutable::now();

        return array_all($times, fn (TimeRange $during): bool => $slots->stillFree($window->workerUserId, $during, $now));
    }

    /** Vyjmenované začátky, které se do okna vejdou; celé okno (bez `starts_at`) žádný konkrétní čas nenabízí (#1815). */
    public function offeredStarts(array $claim): array
    {
        $window = $this->window($claim);
        if ($window === null) {
            return [];
        }
        $starts = [];
        foreach (self::starts($claim['starts_at'] ?? null) as $start) {
            $during = self::during($window, $start);
            if ($during !== null) {
                $starts[] = $during->start;
            }
        }

        return $starts;
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Okno bez opory má vždy radu ({@see retryAdvice()}); předáním končí jen firma bez jasného řemeslníka. */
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

    /**
     * Začátky z tvrzení; prázdné = celé okno. Karty čekající na schválení můžou nést jeden začátek bez seznamu.
     *
     * @return list<mixed>
     */
    private static function starts(mixed $startsAt): array
    {
        return is_array($startsAt) ? array_values($startsAt) : ($startsAt === null ? [] : [$startsAt]);
    }

    /**
     * Celé okno, nebo časy od začátků v `$startsAt` po sobě a bez opakování; `null` = některý se do okna nevejde.
     *
     * @return non-empty-list<TimeRange>|null
     */
    private static function times(FreeWindow $window, mixed $startsAt): ?array
    {
        $times = [];
        foreach (self::starts($startsAt) as $start) {
            $during = self::during($window, $start);
            if ($during === null) {
                return null;
            }
            $times[$during->start->getTimestamp()] = $during;
        }
        ksort($times);

        return $times === [] ? [$window->during] : array_values($times);
    }

    /** Čas od `$startsAt`, který se do okna vejde; `null` = nevejde. */
    private static function during(FreeWindow $window, mixed $startsAt): ?TimeRange
    {
        $start = IsoTimeRange::instant($startsAt);
        if ($start === null || $start >= $window->during->end) {
            return null;
        }
        $during = new TimeRange($start, $window->minutes === null ? $window->during->end : $start->addMinutes($window->minutes));

        return $window->during->contains($during) ? $during : null;
    }
}
