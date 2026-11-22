<?php

namespace App\Domain\CustomerPortal;

use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Odkaz do portálu (CONTEXT: Odkaz do portálu, ADR 0047): osobní odkaz jedné zakázky pro jednoho
 * příjemce, zákazníka nebo kontaktní osobu. Token z URL tu není, jen jeho SHA-256, a ten model
 * nevydává ven (`$hidden`).
 *
 * @property string $id
 * @property string $company_id
 * @property string $job_id
 * @property string $person_id
 * @property string $token_hash
 * @property Carbon|null $revoked_at
 */
final class PortalLink extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'portal_links';

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['revoked_at' => 'immutable_datetime'];
    }

    /** Je člověk příjemcem odkazů zakázky: její zákazník, nebo její kontaktní osoba? */
    public static function isRecipient(Job $job, string $personId): bool
    {
        return strtolower($job->customer_person_id) === strtolower($personId)
            || JobContact::query()->where('job_id', $job->id)->where('person_id', $personId)->exists();
    }
}
