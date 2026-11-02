<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** Hlídá vlastníka Eloquent modelu i tam, kde by RLS vrátila jen nulu. */
trait BelongsToUser
{
    public static function bootBelongsToUser(): void
    {
        static::creating(function (Model $model): void {
            $owner = UserContext::active($model->getConnection()->getName());
            if ($model->getAttribute('user_id') === null) {
                $model->setAttribute('user_id', $owner);
            }
            $assigned = $model->getAttribute('user_id');
            if (! is_string($assigned) || strtolower($assigned) !== $owner) {
                throw new LogicException('Záznam patří jinému uživateli.');
            }
        });
        $guard = function (Model $model): void {
            $owner = $model->getOriginal('user_id');
            $assigned = $model->getAttribute('user_id');
            if (! is_string($owner) || ! is_string($assigned) || strtolower($owner) !== UserContext::active($model->getConnection()->getName())
                || strtolower($assigned) !== strtolower($owner)) {
                throw new LogicException('Záznam patří jinému uživateli nebo nemá vlastníka.');
            }
        };
        static::updating($guard);
        static::deleting($guard);
    }
}
