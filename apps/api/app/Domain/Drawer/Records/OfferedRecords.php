<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Co z druhu se nabídne tomu, kdo čte (#297): Báře v kterémkoli režimu bez záznamů, které si druh nechává
 * ({@see KeptFromAssistant}), všem ostatním (aplikace řemeslníka) všechno. Jediné místo, kde se to podle čtoucího
 * rozhoduje; volá ho jen registr {@see RecordKinds} u hledání, výpisu a součtu. Co se nenabídlo, se nezamlčí: výsledek
 * nese počet takových záznamů a jedinou větu o nich ({@see notes()}), stejnou pro výpis, hledání i součet.
 */
final class OfferedRecords
{
    /**
     * Fakt pro model, když ve výsledku chybí záznamy vymazaných zákazníků: kolik jich je a co s tím; žádné jméno ani
     * částka. TODO(#746): změna textu pro model bez evalu.
     */
    public const string HIDDEN = 'Záznamy zákazníků s vymazanými osobními údaji sama nehledáš, nevypisuješ ani nesčítáš; tady jich chybí %d. '
        .'Řekni řemeslníkovi, že tohle je bez nich a že je najde sám v dokladech; neříkej, že žádné nejsou.';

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
     * Stránka druhu pro čtoucího: výpis, nebo `$read` (hledání textem `$named`) nad tím, co se mu nabízí, a u druhu,
     * který si něco nechává, s počtem záznamů dotazu, které se nenabídly. Počet je z filtrů dotazu (`$list`), ne ze
     * shody s textem: hledání jménem tak neprozradí, že jméno patří vymazanému. Hledání ho nese, jen když nic nenašlo:
     * jinak by ho dostávalo každé hledání ve firmě, která někoho vymazala.
     *
     * @param  RecordKind<Model>  $kind
     * @param  Builder<Model>  $all  záznamy druhu už s pevnou hranicí
     * @param  Closure(Builder<Model>, RecordQuery): RecordPage  $list  výpis druhu
     * @param  (Closure(Builder<Model>): RecordPage)|null  $read  čtení místo výpisu (hledání)
     *
     * @throws Rejection kurzor není z předchozí stránky tohoto dotazu
     *
     * @param-immediately-invoked-callable $list
     * @param-immediately-invoked-callable $read
     */
    public static function page(RecordKind $kind, Builder $all, Actor $actor, RecordQuery $query, Closure $list, ?Closure $read = null, ?TextQuery $named = null): RecordPage
    {
        // Druh, který si nic nenechává, čte přímo dotaz ze zdroje: kopie by ztratila, co si druh k dotazu drží (návštěvy).
        if (! self::keeps($kind, $actor)) {
            return $read === null ? $list($all, $query) : $read($all);
        }
        $offered = self::of($kind, $all->clone(), $actor, $named);
        $page = $read === null ? $list($offered->clone(), $query) : $read($offered->clone());
        if ($read !== null && $page->items !== []) {
            return $page;
        }
        $shown = $read === null ? $page->count : $list($offered, $query)->count;

        return $page->keeping($list($all, $query)->count - $shown);
    }

    /**
     * Nechává si druh před čtoucím nějaké záznamy? Pak registr u součtu spočítá, kolik jich do něj nevstoupilo.
     *
     * @param  RecordKind<Model>  $kind
     */
    public static function keeps(RecordKind $kind, Actor $actor): bool
    {
        return $actor->kind === ActorKind::Assistant && $kind instanceof KeptFromAssistant;
    }

    /**
     * Věty pro model o `$hidden` záznamech, které se nenabídly; bez nich nic.
     *
     * @return list<string>
     */
    public static function notes(int $hidden): array
    {
        return $hidden > 0 ? [sprintf(self::HIDDEN, $hidden)] : [];
    }
}
