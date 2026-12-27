<?php

namespace App\Domain\Exports\Messages;

use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use Illuminate\Database\Eloquent\Builder;

/** Komu jde balík poslat: lidé firmy z kontextu s rolí účetní, bez sloučených. Pro nástroj Báry i měsíční nabídku (#2442). */
final class Accountants
{
    /** @return list<Person> */
    public static function all(): array
    {
        return array_values(PersonMerge::withoutMerged(Person::query()->with(['roles', 'identifiers']))
            ->whereHas('roles', fn (Builder $roles) => $roles->where('role', PersonRole::Accountant->value))->orderBy('id')->get()->all());
    }
}
