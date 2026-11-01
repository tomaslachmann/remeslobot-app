<?php

namespace App\Domain\Company;

use App\Models\User;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Členství uživatele ve firmě s rolí vlastník nebo člen (CONTEXT: Členství).
 *
 * @property string $id
 * @property string $company_id
 * @property string $user_id
 * @property string $role
 */
final class Membership extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = [];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
