<?php

namespace App\Domain\People\Roles;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Role člověka (`person_roles`). Každá role nejvýš jednou, platí všechny současně.
 *
 * @property string $id
 * @property string $company_id
 * @property string $person_id
 * @property PersonRole $role
 */
final class RoleAssignment extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'person_roles';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['role' => PersonRole::class];
    }
}
