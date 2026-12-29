<?php

namespace App\Domain\Jobs;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\People\Person;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Zakázka (CONTEXT: Zakázka): jedna práce pro jednoho zákazníka. Kořen agregátu: stav
 * a kontaktní osoby k ní patří a mění se jen akcemi modulu. Místnost se k zakázce
 * nepřipojuje sloupcem, ale kapitolou u zprávy (`room_messages.job_id`) a hledá se
 * aktuálně přes {@see JobLookup}.
 *
 * @property string $id
 * @property string $company_id
 * @property string $customer_person_id
 * @property string $title
 * @property string|null $job_site_address
 * @property string|null $job_site_place_id
 * @property list<string>|null $job_site_offered_place_ids
 * @property JobStatus $status
 * @property bool $status_overridden
 * @property CloseReason|null $close_reason
 * @property string|null $close_note
 * @property string $source_channel
 * @property int $version
 */
final class Job extends Model
{
    /** Jméno typu entity „zakázka“ v odkazech na entity ({@see EntityRef}). */
    public const string ENTITY = 'job';

    public static function ref(string $id): EntityRef
    {
        return new EntityRef(self::ENTITY, $id);
    }

    use BelongsToCompany, HasUuids;

    /** Nejdelší název zakázky ve znacích (sloupec `jobs.title`). */
    public const int TITLE_MAX_LENGTH = 255;

    /** Název zakázky, jejímuž zákazníkovi se vymazaly údaje (#296): název ho mohl jmenovat a prázdný být nesmí. */
    public const string ERASED_TITLE = 'Zakázka';

    protected $table = 'jobs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => JobStatus::class,
            'status_overridden' => 'boolean',
            'close_reason' => CloseReason::class,
            'job_site_offered_place_ids' => 'array',
            'version' => 'integer',
        ];
    }

    /**
     * Zakázky bez těch založených omylem: v Šuplíku se schovají (přihrádka i zakázky v detailu člověka, zakladatel
     * 25. 11. 2026, #1574); hledání a filtr stavu je najdou. Jediná definice schování.
     *
     * @param  Builder<self>  $jobs
     * @return Builder<self>
     */
    public static function withoutCreatedByMistake(Builder $jobs): Builder
    {
        return $jobs->where(fn (Builder $kept) => $kept->whereNull('close_reason')->orWhere('close_reason', '!=', CloseReason::CreatedByMistake->value));
    }

    /**
     * Název zakázky bez okolních mezer; prázdný nebo příliš dlouhý je odmítnutí `invalid_title`.
     * Jediná definice mezí názvu pro založení i přejmenování.
     *
     * @throws Rejection
     */
    public static function checkedTitle(string $title): string
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > self::TITLE_MAX_LENGTH) {
            throw new Rejection('invalid_title', 'Zakázka musí mít název do '.self::TITLE_MAX_LENGTH.' znaků.');
        }

        return $title;
    }

    /**
     * @return BelongsTo<Person, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'customer_person_id');
    }

    /**
     * @return HasMany<JobContact, $this>
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(JobContact::class);
    }

    /** Jedná člověk o této zakázce: je její zákazník, nebo její kontaktní osoba? */
    public function involves(string $personId): bool
    {
        return strtolower($this->customer_person_id) === strtolower($personId)
            || $this->contacts()->where('person_id', $personId)->exists();
    }

    public function site(): ?JobSite
    {
        $site = JobSite::fromText($this->job_site_address);

        return $site === null ? null : new JobSite($site->address, $this->job_site_place_id);
    }

    /**
     * `place_id`, která geocoding nabídl k neověřené adrese zakázky: jen jedním z nich jde místo
     * ověřit ({@see SetJobSite}).
     *
     * @return list<string>
     */
    public function offeredPlaceIds(): array
    {
        return $this->job_site_offered_place_ids ?? [];
    }
}
