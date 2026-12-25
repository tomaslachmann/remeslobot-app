<?php

namespace App\Domain\Documents\Customer;

use App\Domain\Documents\Document;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Doklad vymazaného (#297, ADR 0040): doklad, jehož zákazník ({@see DocumentCustomer}) má vymazané osobní údaje
 * (`erased_at`). Jediná definice toho pojmu; rozhoduje fakt z dat, ne snímek ani text. Doklad sám se výmazem nemění,
 * jméno odběratele nese dál jen on, takže ho nic dalšího (karta, věta Báry) z jeho snímku neopisuje.
 */
final class ErasedCustomerDocuments
{
    /** Je `$document` doklad vymazaného? Čte ve firmě z kontextu volajícího. */
    public static function includes(Document $document): bool
    {
        return self::of(Document::query()->whereKey($document->id))->exists();
    }

    /** Jsou doklady zakázky nebo člověka `$owner` doklady vymazaného? Zakázka podle svého zákazníka. */
    public static function ownedBy(Job|Person $owner): bool
    {
        return $owner instanceof Job ? JobCustomer::erased($owner->id) : $owner->erased_at !== null;
    }

    /**
     * `$documents` zúžené na doklady vymazaných.
     *
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    public static function of(Builder $documents): Builder
    {
        return $documents->where(fn (Builder $erased) => $erased
            ->whereIn('job_id', JobCustomer::jobsOfErased()->select('id'))
            ->orWhereIn('person_id', Person::query()->whereNotNull('erased_at')->select('id')));
    }

    /**
     * `$documents` bez dokladů vymazaných: co Bára smí sama najít, nabídnout a připomenout.
     *
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    public static function without(Builder $documents): Builder
    {
        return $documents->whereNotIn('id', self::of(Document::query())->select('id'));
    }

    /**
     * `$documents`, které po načtení nemají u dokladů vymazaných jméno odběratele ani důvod opravy (volný text, může
     * v něm být osobní údaj): Bára čte doklad podle čísla bez nich, aby se neuložily znovu do jejího rozhovoru. Jen pro čtení, načtený doklad se neukládá.
     *
     * @param  Builder<Document>  $documents
     * @return Builder<Document>
     */
    public static function unnamed(Builder $documents): Builder
    {
        return $documents->afterQuery(function (Collection $loaded): void {
            $erased = self::of(Document::query()->whereKey($loaded->modelKeys()))->pluck('id')->flip();
            foreach ($loaded as $document) {
                if ($document instanceof Document && $erased->has($document->id)) {
                    $document->buyer_snapshot = [...$document->buyer_snapshot ?? [], 'name' => null];
                    $document->correction_reason = null;
                }
            }
        });
    }
}
