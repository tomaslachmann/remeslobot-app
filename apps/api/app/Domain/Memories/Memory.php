<?php

namespace App\Domain\Memories;

use App\Domain\Jobs\Job;
use App\Domain\Memories\Actions\ForgetMemory;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\People\Person;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Paměť (CONTEXT: Paměť): co Bára ví, s původem. Zapisuje ji a opravuje jen
 * {@see RememberMemory}, zapomíná {@see ForgetMemory}. Paměť s `forgotten_at` už Bára nedrží:
 * buď ji nahradila oprava (text zůstal jako historie), nebo ji řemeslník nechal zapomenout
 * (`text` je `null` a zbyla jen kostra). Paměť s `about_money` se týká peněz a slyší ji jen
 * vlastník firmy ({@see MemoryAudience}).
 *
 * @property string $id
 * @property string $company_id
 * @property MemorySubject $subject_type
 * @property string|null $person_id
 * @property string|null $job_id
 * @property string|null $user_id
 * @property MemoryKind $kind
 * @property string|null $text
 * @property MemoryOrigin $origin
 * @property string|null $origin_ref
 * @property CarbonImmutable|null $valid_until
 * @property string|null $supersedes_id
 * @property CarbonImmutable|null $forgotten_at
 * @property string|null $invocation_id
 * @property bool $about_money
 * @property CarbonImmutable $created_at
 * @property-read Person|null $person
 * @property-read Job|null $job
 */
final class Memory extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'memories';

    protected $guarded = [];

    /** Čas s mikrosekundami. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected function casts(): array
    {
        return [
            'subject_type' => MemorySubject::class,
            'kind' => MemoryKind::class,
            'origin' => MemoryOrigin::class,
            'about_money' => 'boolean',
            'valid_until' => 'immutable_datetime',
            'forgotten_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /**
     * Člověk, o kterém paměť je; jen u subjektu `person`.
     *
     * @return BelongsTo<Person, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /**
     * Zakázka, o které paměť je; jen u subjektu `job`.
     *
     * @return BelongsTo<Job, $this>
     */
    public function job(): BelongsTo
    {
        return $this->belongsTo(Job::class);
    }
}
