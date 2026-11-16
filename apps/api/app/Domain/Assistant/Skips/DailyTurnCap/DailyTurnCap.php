<?php

namespace App\Domain\Assistant\Skips\DailyTurnCap;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Skips\TurnSkip;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Denní strop tahů na zákazníka (K10, ADR 0041, návrh §1.6; #235): pojistka proti smyčce se zákazníkem, ne pravidlo,
 * kdy Bára odpovídá. Zákazník je místnost (jako u stropu zahajovaných zpráv) a den je den firmy v jejím pásmu.
 * Počítají se jen tahy `customer` a `phone`, které spustil zákazník: navazující tah, který předává slova
 * řemeslníka ({@see TurnSources::followingUp()}), se nepočítá a strop ho nezastaví; tahy `watcher` a `tradesman`
 * se pojistky netýkají vůbec. Hovor je jeden tah `phone` (#1047), takže se počítá jednou, ať v něm proběhne
 * cokoli. Počítá se každý tah zákazníka téhož dne, i ten, který už skončil po stropu.
 *
 * Nad stropem platí výjimka z invariantu odchozí zprávy (návrh §1.3): první tah téhož dne nad stropem model nezavolá
 * a zákazník dostane jednu šablonu předání ({@see FallbackReason::DailyTurnCap}), další tahy téhož dne model
 * nezavolají a zákazník nedostane nic ({@see FallbackReason::OverDailyTurnCap}). Pořadí tahu se počítá z tahů
 * založených před ním, takže převzatý tah dopadne stejně jako první pokus.
 */
final readonly class DailyTurnCap implements TurnSkip
{
    /** Strop tahů na zákazníka za den (rozhodnutí zakladatele K10, 2. 11. 2026). */
    public const int PER_DAY = 40;

    /** Režimy, jejichž tahy spouští zákazník a do stropu se počítají. */
    private const array MODES = [AssistantMode::Customer, AssistantMode::Phone];

    public function __construct(private TurnSources $sources) {}

    public function name(): string
    {
        return 'daily_turn_cap';
    }

    public function reason(AssistantTurn $turn): ?FallbackReason
    {
        if (! in_array($turn->mode, self::MODES, true) || in_array($turn->trigger, $this->sources->followingUp(), true)) {
            return null;
        }
        $before = CompanyContext::run($turn->companyId, fn (): int => $this->counted($turn->subjectType, $turn->subjectId, $turn->startedAt)
            ->whereRaw('(created_at, id) < (select earlier.created_at, earlier.id from assistant_turns earlier where earlier.id = ?)', [$turn->id])
            ->count());

        return match (true) {
            $before < self::PER_DAY => null,
            $before === self::PER_DAY => FallbackReason::DailyTurnCap,
            default => FallbackReason::OverDailyTurnCap,
        };
    }

    /**
     * Dosáhl zákazník místnosti `$roomId` dnes (den firmy) stropu? Pro začátek hovoru (`/calls`, #1047): po stropu
     * jde hovor bez mozku, se šablonou předání a vzkazem jen s číslem a časem (`skip_extraction`).
     *
     * TODO(#1047): `/calls` ještě není; napojí ho hovor jako jeden tah `phone` bez modelu.
     */
    public function reached(string $companyId, string $roomId): bool
    {
        return CompanyContext::run($companyId, fn (): bool => $this->counted(RoomTurnSubject::NAME, $roomId, CarbonImmutable::now())->count() >= self::PER_DAY);
    }

    /**
     * Tahy zákazníka nad subjektem v den firmy, do kterého patří okamžik `$at`. Čte ve firmě z `CompanyContext::run()`.
     *
     * @return Builder<TurnRecord>
     */
    private function counted(string $subjectType, string $subjectId, CarbonImmutable $at): Builder
    {
        $timezone = Company::current()->timezone;
        $date = $timezone->localDate($at);
        $day = $timezone->days($date, $date);

        return TurnRecord::query()
            ->where(['subject_type' => $subjectType, 'subject_id' => $subjectId])
            ->whereIn('mode', array_map(fn (AssistantMode $mode): string => $mode->value, self::MODES))
            ->whereNotIn('trigger', $this->sources->followingUp())
            ->where('created_at', '>=', $day->start->format('Y-m-d H:i:s.uP'))
            ->where('created_at', '<', $day->end->format('Y-m-d H:i:s.uP'));
    }
}
