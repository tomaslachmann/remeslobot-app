<?php

namespace App\Domain\Company\Details;

use App\Domain\BusinessRegister\EconomicActivity;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Seznam ekonomických činností firmy se v databázi ukládá jako JSON, v doméně jsou to hodnoty.
 *
 * @implements CastsAttributes<list<EconomicActivity>|null, list<EconomicActivity>|null>
 */
final class EconomicActivitiesCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new LogicException('Ekonomické činnosti v databázi nejsou JSON.');
        }

        /** @var list<array{code: string, name: string|null}> $items */
        $items = json_decode($value, true, flags: JSON_THROW_ON_ERROR);

        return array_map(EconomicActivity::fromArray(...), $items);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return json_encode(array_map(fn (EconomicActivity $activity) => $activity->toArray(), $value), JSON_THROW_ON_ERROR);
    }
}
