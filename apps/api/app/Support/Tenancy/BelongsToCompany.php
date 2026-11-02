<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Model patří jedné firmě: dotazy filtruje podle kontextu, při vytvoření doplní
 * `company_id` z kontextu a čtení i zápis dovolí jen v `CompanyContext::run()` své firmy
 * na spojení modelu. (RLS by čtení bez kontextu tiše vrátila prázdné a UPDATE a DELETE
 * bez kontextu nebo v cizím kontextu jen tiše provedla na 0 řádcích.)
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope(new CompanyScope);

        static::creating(function (Model $model): void {
            $companyId = CompanyContext::active($model->getConnection()->getName());

            if ($model->getAttribute('company_id') === null) {
                $model->setAttribute('company_id', $companyId);
            }
        });

        $guard = function (Model $model): void {
            $owner = $model->getOriginal('company_id');

            if (! is_string($owner)) {
                throw new LogicException(sprintf('%s je načtený bez company_id, takže ho nejde bezpečně změnit ani smazat.', $model::class));
            }
            if (strtolower($owner) !== CompanyContext::active($model->getConnection()->getName())) {
                throw new LogicException(sprintf('%s patří jiné firmě než kontext.', $model::class));
            }
        };

        static::updating($guard);
        static::deleting($guard);
    }
}
