<?php

namespace App\Domain\Jobs;

use App\Domain\People\Person;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Zakázka (CONTEXT: Zakázka): jedna práce pro jednoho zákazníka. Kořen agregátu: stav,
 * kontaktní osoby i vazba na místnost zákazníka patří k ní a mění se jen akcemi modulu.
 *
 * @property string $id
 * @property string $company_id
 * @property string $customer_person_id
 * @property string|null $room_id
 * @property string $title
 * @property string|null $job_site_address
 * @property JobStatus $status
 * @property bool $status_overridden
 * @property CloseReason|null $close_reason
 * @property string|null $close_note
 * @property JobSource $source_channel
 * @property int $version
 */
final class Job extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'jobs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => JobStatus::class,
            'status_overridden' => 'boolean',
            'close_reason' => CloseReason::class,
            'source_channel' => JobSource::class,
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Person, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'customer_person_id');
    }

    /**
     * @return BelongsTo<Room, $this>
     */
    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /**
     * @return HasMany<JobContact, $this>
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(JobContact::class);
    }

    public function site(): ?JobSite
    {
        return JobSite::fromText($this->job_site_address);
    }
}
