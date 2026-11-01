<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Model patří jedné firmě: dotazy filtruje podle kontextu, při vytvoření doplní
 * `company_id` z kontextu a změnu ani smazání nedovolí mimo kontext své firmy.
 * (RLS by UPDATE a DELETE v cizím kontextu jen tiše provedla na 0 řádcích.)
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope(new CompanyScope);

        static::creating(function (Model $model): void {
            if ($model->getAttribute('company_id') === null) {
                $model->setAttribute('company_id', CompanyContext::require());
            }
        });

        $guard = function (Model $model): void {
            if ($model->getOriginal('company_id') !== CompanyContext::require()) {
                throw new LogicException(sprintf('%s patří jiné firmě než kontext.', $model::class));
            }
        };

        static::updating($guard);
        static::deleting($guard);
    }
}
