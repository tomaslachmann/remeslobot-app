<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * První vrstva oddělení firem v aplikaci. Druhá je RLS v databázi.
 * Bez kontextu nevrátí nic (fail-closed). S firmou čte jen v `CompanyContext::run()` na
 * spojení modelu; pod samotným `actingFor()` selže, místo aby RLS tiše vrátila prázdno.
 *
 * @implements Scope<Model>
 */
final class CompanyScope implements Scope
{
    /**
     * @param  Builder<covariant Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        if (CompanyContext::current() === null) {
            $builder->whereRaw('false');

            return;
        }

        $builder->where($model->qualifyColumn('company_id'), CompanyContext::active($model->getConnection()->getName()));
    }
}
