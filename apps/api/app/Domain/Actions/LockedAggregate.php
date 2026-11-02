<?php

namespace App\Domain\Actions;

use Illuminate\Database\Eloquent\Model;

/**
 * Agregát firmy z kontextu akce, zamčený `FOR UPDATE` do konce transakce. ID z příkazu,
 * které není UUID nebo patří jiné firmě, je 404 ({@see AggregateLookup}).
 */
final class LockedAggregate
{
    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return TModel
     */
    public static function find(string $model, string $id): Model
    {
        return AggregateLookup::find($model, $id, forUpdate: true);
    }
}
