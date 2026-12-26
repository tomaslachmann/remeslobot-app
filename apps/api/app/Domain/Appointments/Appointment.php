<?php

namespace App\Domain\Appointments;

use App\Domain\Appointments\Events\BelongsToAppointment;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Termín (CONTEXT: Termín): čas u zákazníka k jedné zakázce, domluvený až po potvrzení obou
 * stran. Kořen agregátu; části (dny) a stav se mění jen akcemi modulu přes {@see Appointments}.
 *
 * @property string $id
 * @property string $company_id
 * @property string $job_id
 * @property string $worker_user_id
 * @property AppointmentKind $kind
 * @property AppointmentState $state
 * @property Proposer $proposed_by
 * @property CarbonImmutable|null $hold_expires_at
 * @property CarbonImmutable|null $hold_extended_at
 * @property string|null $timer
 * @property CarbonImmutable|null $timer_at
 * @property CarbonImmutable|null $reminded_at
 * @property CarbonImmutable|null $escalated_at
 * @property EndReason|null $end_reason
 * @property string|null $replaces_appointment_id
 * @property int $version
 * @property CarbonImmutable $created_at
 * @property CarbonInterface $updated_at
 */
final class Appointment extends Model
{
    use BelongsToCompany, HasUuids;

    /** Druh agregátu událostí termínu v logu událostí ({@see BelongsToAppointment::aggregate()}). */
    public const string AGGREGATE = 'appointment';

    protected $table = 'appointments';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => AppointmentKind::class,
            'state' => AppointmentState::class,
            'proposed_by' => Proposer::class,
            'end_reason' => EndReason::class,
            'hold_expires_at' => 'immutable_datetime',
            'hold_extended_at' => 'immutable_datetime',
            'timer_at' => 'immutable_datetime',
            'reminded_at' => 'immutable_datetime',
            'escalated_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }

    /**
     * Čekající přesun domluveného termínu (nejvýš jeden, částečný unikát v databázi).
     *
     * @return Builder<self>
     */
    public static function pendingRescheduleOf(string $originalId): Builder
    {
        return self::query()
            ->where('replaces_appointment_id', $originalId)
            ->whereIn('state', array_column(Side::awaitingStates(), 'value'));
    }

    /** Platí domluvený čas dál: termín je domluvený a nejedná se o jeho přesunu? */
    public function standsAgreed(): bool
    {
        return $this->state === AppointmentState::Agreed && self::pendingRescheduleOf($this->id)->doesntExist();
    }

    /**
     * Termín sám a termín, který nahrazuje: nový čas se s nimi nesráží (návrh jiného času i jeho
     * ověření předem v kartě „Jiný čas“).
     *
     * @return list<string>
     */
    public function ownTimeIds(): array
    {
        return array_values(array_filter([$this->id, $this->replaces_appointment_id]));
    }

    /**
     * Termíny zakázky (i skončené), od nejstaršího.
     *
     * @return Builder<self>
     */
    public static function ofJob(string $jobId): Builder
    {
        return self::query()->where('job_id', $jobId)->orderBy('created_at')->orderBy('id');
    }

    /**
     * Platí na zakázce jiný termín téhož druhu, který vznikl až po konci tohohle? Zákazník už si místo uvolněného termínu
     * vybral jiný čas, takže nabídka náhradních časů by mu nic neřekla (#231).
     */
    public function hasNewerTime(): bool
    {
        $live = array_filter(AppointmentState::cases(), fn (AppointmentState $state): bool => $state->occupiesTime());

        return self::ofJob($this->job_id)->where('kind', $this->kind)->where('created_at', '>=', $this->updated_at)
            ->whereIn('state', array_column($live, 'value'))->exists();
    }

    /**
     * Části termínu po sobě.
     *
     * @return list<TimeRange>
     */
    public function parts(): array
    {
        return array_values($this->days()->get()->map(fn (AppointmentDay $day) => $day->during())->all());
    }

    /**
     * Co Bára o termínu ví: stejná fakta v `get_job_details` i v opoře tvrzení o termínu.
     *
     * @return array{id: string, state: string, parts: list<array{starts_at: string, ends_at: string}>}
     */
    public function facts(Timezone $timezone): array
    {
        return $this->factsWith(fn (TimeRange $part): array => IsoTimeRange::toFieldsIn($part, $timezone));
    }

    /**
     * {@see facts()} s částmi v podobě, kterou dá volající (nástroj v hovoru i slovy, #1020).
     *
     * @template TPart of array{starts_at: string, ends_at: string}
     *
     * @param  Closure(TimeRange): TPart  $part
     * @return array{id: string, state: string, parts: list<TPart>}
     */
    public function factsWith(Closure $part): array
    {
        return [
            'id' => $this->id,
            'state' => $this->state->value,
            'parts' => array_map($part, $this->parts()),
        ];
    }

    /** Začátek termínu (první části). */
    public function startsAt(): CarbonImmutable
    {
        return $this->days()->firstOrFail()->starts_at;
    }

    /** Začátek termínu, který tenhle přesouvá; `null` u termínu, který není přesun. */
    public function originalStartsAt(): ?CarbonImmutable
    {
        return $this->replaces_appointment_id === null ? null : self::query()->findOrFail($this->replaces_appointment_id)->startsAt();
    }

    /**
     * Do kdy má smysl čekat na zákazníka: do začátku termínu, u přesunu nejpozději do začátku původního. Pak se
     * nepotvrzený termín uvolní bez otázky (zakladatel k review #185, kolo 2; přesun zakladatel 23. 12. 2026 výběrem:
     * „Ano, uvolnit a dát vědět (Doporučeno)“).
     */
    public function awaitsAtMostUntil(): CarbonImmutable
    {
        $start = $this->startsAt();

        return min($start, $this->originalStartsAt() ?? $start);
    }

    /**
     * Konec termínu (konec poslední části), `null` u termínu bez částí. Jediné místo, které to v PHP počítá; v dotazu
     * říká totéž `PastVisits::ENDS_AT`.
     */
    public function endsAt(): ?CarbonImmutable
    {
        $ends = array_map(fn (TimeRange $part) => $part->end, $this->parts());

        return $ends === [] ? null : max($ends);
    }

    /**
     * @return HasMany<AppointmentDay, $this>
     */
    public function days(): HasMany
    {
        return $this->hasMany(AppointmentDay::class)->orderByRaw('lower(during)');
    }
}
