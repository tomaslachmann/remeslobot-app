<?php

namespace App\Domain\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Agregát firmy z kontextu akce, zamčený `FOR UPDATE` do konce transakce. ID z příkazu,
 * které není UUID nebo patří jiné firmě, je {@see ModelNotFoundException} (HTTP 404), ne
 * chyba SQL z převodu na `uuid` (500).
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
        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel($model, [$id]);
        }

        return $model::query()->lockForUpdate()->findOrFail($id);
    }
}
