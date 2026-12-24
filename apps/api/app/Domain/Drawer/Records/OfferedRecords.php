<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Documents\Totals\ExactAmount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Co z druhu se nabídne tomu, kdo čte (#297): Báře v kterémkoli režimu bez záznamů, které si druh nechává
 * ({@see KeptFromAssistant}), všem ostatním (aplikace řemeslníka) všechno. Jediné místo, kde se to podle čtoucího
 * rozhoduje; volá ho jen registr {@see RecordKinds} u hledání, výpisu a součtu.
 */
final class OfferedRecords
{
    /** Věta pro model u součtu, do kterého něco nevstoupilo. TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_IN_TOTAL = 'Doklady zákazníků s vymazanými osobními údaji v součtu nejsou. Řekni, že součet je bez nich a že je řemeslník najde v dokladech.';

    /**
     * @param  RecordKind<Model>  $kind
     * @param  Builder<Model>  $records  záznamy druhu už s pevnou hranicí
     * @param  TextQuery|null  $named  text hledání
     * @return Builder<Model>
     */
    public static function of(RecordKind $kind, Builder $records, Actor $actor, ?TextQuery $named = null): Builder
    {
        return $actor->kind === ActorKind::Assistant && $kind instanceof KeptFromAssistant ? $kind->offered($records, $named) : $records;
    }

    /**
     * Poznámka k součtu `$sum` z nabídnutých záznamů, když by se všemi `$records` vyšel jinak.
     *
     * @param  RecordKind<Model>  $kind
     * @param  Builder<Model>  $records  záznamy druhu s pevnou hranicí, i ty, které se nenabízejí
     * @return list<string>
     */
    public static function notes(RecordKind $kind, Measure $measure, Builder $records, RecordQuery $query, Actor $actor, int $sum): array
    {
        $kept = $actor->kind === ActorKind::Assistant && $kind instanceof KeptFromAssistant;

        return $kept && ExactAmount::sum($measure->amounts($records, $query)) !== $sum ? [self::NOT_IN_TOTAL] : [];
    }
}
