<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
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
     * Nechává si druh před čtoucím nějaké záznamy? Pak registr součet porovná s úplným a rozdíl řekne.
     *
     * @param  RecordKind<Model>  $kind
     */
    public static function keeps(RecordKind $kind, Actor $actor): bool
    {
        return $actor->kind === ActorKind::Assistant && $kind instanceof KeptFromAssistant;
    }
}
