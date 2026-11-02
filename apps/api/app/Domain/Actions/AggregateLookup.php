<?php

namespace App\Domain\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Agregát firmy z kontextu podle ID z příkazu. ID, které není UUID nebo patří jiné firmě,
 * není ničí: {@see ModelNotFoundException} (HTTP 404), ne chyba SQL z převodu na `uuid` (500).
 * Bez zámku; zamčený agregát vrací {@see LockedAggregate}.
 */
final class AggregateLookup
{
    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return TModel
     */
    public static function find(string $model, string $id, bool $forUpdate = false): Model
    {
        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel($model, [$id]);
        }

        $query = $model::query();

        return ($forUpdate ? $query->lock('for no key update') : $query)->findOrFail($id);
    }

    /**
     * @param  class-string<Model>  $model
     */
    public static function exists(string $model, string $id): bool
    {
        return Str::isUuid($id) && $model::query()->whereKey($id)->exists();
    }
}
