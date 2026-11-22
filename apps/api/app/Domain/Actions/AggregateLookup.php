<?php

namespace App\Domain\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Agregát firmy z kontextu podle ID z příkazu. ID, které není UUID nebo patří jiné firmě,
 * není ničí: {@see ModelNotFoundException} (HTTP 404), ne chyba SQL z převodu na `uuid` (500).
 * Bez zámku; zamčený pro úpravu vrací {@see LockedAggregate}, pro odkaz {@see self::shared()}.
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
        return self::locked($model, $id, $forUpdate ? 'for no key update' : null);
    }

    /**
     * Agregát zamčený `FOR SHARE` do konce transakce: koliduje se zámkem pro úpravu, se sdíleným ne.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return TModel
     */
    public static function shared(string $model, string $id): Model
    {
        return self::locked($model, $id, 'for share');
    }

    /**
     * @param  class-string<Model>  $model
     */
    public static function exists(string $model, string $id): bool
    {
        return Str::isUuid($id) && $model::query()->whereKey($id)->exists();
    }

    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return TModel
     */
    private static function locked(string $model, string $id, ?string $lock): Model
    {
        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel($model, [$id]);
        }

        $query = $model::query();

        return ($lock === null ? $query : $query->lock($lock))->findOrFail($id);
    }
}
