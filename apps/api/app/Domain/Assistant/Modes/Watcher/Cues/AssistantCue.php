<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

use App\Domain\Assistant\RunAssistantTurn;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Podnět (CONTEXT: Podnět, ADR 0044): důvod, aby se parťák nad subjektem zamyslel. Kořen agregátu,
 * vzniká jen přes {@see Actions\RecordCue}, tah ho bere přes {@see Actions\TakeCues}. Tentýž zdroj
 * nezaloží podnět dvakrát (UNIQUE `company_id`, `kind`, `source_ref`).
 *
 * @property string $id
 * @property string $company_id
 * @property string $subject_type
 * @property string $subject_id
 * @property CueKind $kind
 * @property string $source_ref
 * @property CarbonImmutable $due_at
 * @property CarbonImmutable|null $wake_requested_at
 * @property CarbonImmutable|null $batched_at
 * @property CueStatus $status
 * @property CueDropReason|null $drop_reason
 * @property string|null $merged_into
 * @property string|null $turn_id
 * @property string $local_date
 */
final class AssistantCue extends Model
{
    use BelongsToCompany, HasUuids;

    /** Rezerva nad životem jobu: pokus spuštěný těsně před koncem ještě doběhne (timeout fronty 180 s). */
    private const int WAKE_MARGIN_MINUTES = 5;

    /** Jak dlouho po `due_at` se podnět po ztraceném jobu znovu budí. Pak už by jen stál peníze. */
    private const int REWAKE_WITHIN_HOURS = 24;

    protected $table = 'assistant_cues';

    protected $guarded = [];

    /** Čas s mikrosekundami: podněty se řadí podle `due_at`. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected function casts(): array
    {
        return [
            'kind' => CueKind::class,
            'status' => CueStatus::class,
            'drop_reason' => CueDropReason::class,
            'due_at' => 'immutable_datetime',
            'batched_at' => 'immutable_datetime',
            'wake_requested_at' => 'immutable_datetime',
        ];
    }

    /**
     * Čekající podněty subjektu, které už může vzít tah: slučuje je jen zámek subjektu, takže tah
     * vezme všechny. Podnět na později (zítřejší „podívej se znovu“, dávka) počká.
     *
     * @return Builder<self>
     */
    public static function awaitingTurn(string $subjectType, string $subjectId, CarbonInterface $now): Builder
    {
        return self::ofSubject($subjectType, $subjectId)
            ->where('status', CueStatus::Pending)
            ->where(fn (Builder $query) => self::whereDue($query, $now));
    }

    /**
     * Čekající podněty subjektu, které má smysl probudit: ještě nebyly zařazené, nebo se jejich job
     * ztratil. Značka `wake_requested_at` platí jen po dobu života jobu; podnět, který se od svého
     * `due_at` nedočkal ani za {@see self::REWAKE_WITHIN_HOURS} hodin, se znovu nebudí.
     *
     * TODO(#224): dokud tah podněty nepřebírá, zůstávají `pending` a plánovač pro každý posílá
     * prázdný job, jakmile značka propadne. Převzetím ({@see Actions\TakeCues}) to skončí.
     *
     * @return Builder<self>
     */
    public static function awaitingWake(string $subjectType, string $subjectId, CarbonInterface $now): Builder
    {
        return self::awaitingTurn($subjectType, $subjectId, $now)->where(fn (Builder $wakeable) => $wakeable
            ->whereNull('wake_requested_at')
            ->orWhere(fn (Builder $lost) => $lost
                ->where('wake_requested_at', '<=', self::wakeExpiredBefore($now))
                ->where('due_at', '>=', self::oldestRewake($now))));
    }

    /**
     * Zralé podněty všech firem pro plánovač, stejná pravidla jako {@see self::awaitingWake()}.
     *
     * @return list<object{company_id: string, id: string}>
     */
    public static function dueForWake(CarbonInterface $now, int $limit): array
    {
        /** @var list<object{company_id: string, id: string}> $due */
        $due = DB::select('select company_id, id from assistant_cues_due(?, ?::text[], ?, ?, ?)', [
            $now->toIso8601ZuluString('microsecond'),
            '{'.implode(',', array_column(CueKind::wakingAtOnce(), 'value')).'}',
            self::wakeExpiredBefore($now),
            self::oldestRewake($now),
            $limit,
        ]);

        return $due;
    }

    /**
     * Podněty jednoho subjektu. ID samo nestačí: druh subjektu je součástí jeho identity.
     *
     * @return Builder<self>
     */
    public static function ofSubject(string $subjectType, string $subjectId): Builder
    {
        return self::query()->where('subject_type', $subjectType)->where('subject_id', $subjectId);
    }

    /**
     * Kolik tahů za den se počítá do stropu v rozsahu `$query`. Co tah vzal, je jeden tah, ať vzal
     * podnětů kolik chtěl. Co čeká a přišla na to řada, se počítá každé zvlášť, protože tah ještě
     * neběžel a nikdo neví, kolik z toho vezme. Do stropu jdou jen {@see CueKind::capped()}.
     *
     * @param  Builder<self>  $query
     */
    public static function countedTurns(Builder $query, string $localDate, CarbonInterface $now): int
    {
        return $query
            ->where('local_date', $localDate)
            ->whereIn('kind', CueKind::capped())
            ->where(fn (Builder $counted) => $counted
                ->where('status', CueStatus::Thought)
                ->orWhere(fn (Builder $waiting) => self::whereDue($waiting->where('status', CueStatus::Pending), $now)))
            ->distinct()
            ->count(DB::raw('coalesce(turn_id, id)'));
    }

    private static function wakeExpiredBefore(CarbonInterface $now): string
    {
        return $now->toImmutable()->subMinutes(RunAssistantTurn::RETRY_MINUTES + self::WAKE_MARGIN_MINUTES)->toIso8601ZuluString('microsecond');
    }

    private static function oldestRewake(CarbonInterface $now): string
    {
        return $now->toImmutable()->subHours(self::REWAKE_WITHIN_HOURS)->toIso8601ZuluString('microsecond');
    }

    /**
     * Přišla na podnět řada? Podnět z {@see CueKind::wakingAtOnce()} budí, jakmile vznikl, a na hodiny
     * nečeká; čeká jen v dávce. Ostatní druhy čekají na své `due_at`.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    private static function whereDue(Builder $query, CarbonInterface $now): Builder
    {
        return $query->where(fn (Builder $due) => $due
            ->where('due_at', '<=', $now->toIso8601ZuluString('microsecond'))
            ->orWhere(fn (Builder $atOnce) => $atOnce->whereNull('batched_at')->whereIn('kind', CueKind::wakingAtOnce())));
    }
}
