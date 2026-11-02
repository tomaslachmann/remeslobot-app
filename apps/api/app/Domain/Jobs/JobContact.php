<?php

namespace App\Domain\Jobs;

use App\Domain\People\Person;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Kontaktní osoba zakázky (CONTEXT: Kontaktní osoba): člověk, se kterým řemeslník u této
 * zakázky jedná, pokud to není sám zákazník. Poznámka je volný text, do událostí nepatří.
 *
 * @property string $id
 * @property string $company_id
 * @property string $job_id
 * @property string $person_id
 * @property string|null $note
 */
final class JobContact extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'job_contacts';

    protected $guarded = [];

    /**
     * @return BelongsTo<Job, $this>
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(Job::class);
    }

    /**
     * @return BelongsTo<Person, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
