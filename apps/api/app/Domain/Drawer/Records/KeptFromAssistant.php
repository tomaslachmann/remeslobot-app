<?php

namespace App\Domain\Drawer\Records;

use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Papers\Papers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Druh se záznamy, které po výmazu zákazníka zůstávají (doklady, platby, nabídky, podepsané dokumenty): řemeslník je v aplikaci dál vidí,
 * Bára je sama nenajde, nevypíše ani nesečte (#297, zásada „co zůstalo, Bára sama nepoužívá“, ADR 0040). Uplatní ho
 * {@see OfferedRecords}; podle adresy, kterou Bára dostala z hledání podle čísla,
 * záznam přečte, druh bez čísla ne ({@see KeptFromReading}).
 *
 * @template TModel of Model
 */
interface KeptFromAssistant
{
    /**
     * `$records` bez záznamů vymazaných zákazníků ({@see ErasedCustomerDocuments}, {@see Papers::withoutErased()}); s textem hledání `$named` smí zůstat
     * záznam dokladu, jehož celé číslo text je: ten řemeslník jmenoval sám.
     *
     * @param  Builder<TModel>  $records
     * @return Builder<TModel>
     */
    public function offered(Builder $records, ?TextQuery $named): Builder;
}
