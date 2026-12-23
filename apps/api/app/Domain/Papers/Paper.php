<?php

namespace App\Domain\Papers;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Events\EventType;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dokument (CONTEXT: Dokument, #2285): písemnost, kterou firma připraví pro zákazníka. Řádek drží jen vazbu, název
 * a stav, obsah je v neměnných verzích ({@see PaperVersion}). Zapisují ho jen akce v `Papers\Actions` přes `Actions::run`.
 * Zamčený (`locked_at`, první podpis) se už nemění, hlídá to i databáze; zamyká a podepisuje až #2289.
 *
 * @property string $id
 * @property string $company_id
 * @property string|null $job_id zakázka dokumentu; bez ní patří přímo člověku `person_id`
 * @property string|null $person_id
 * @property string $title název poslední verze, pro výpis
 * @property int $version verze agregátu, posouvá ji každá akce (ADR 0038); pořadí obsahu je {@see PaperVersion::$number}
 * @property CarbonImmutable|null $locked_at
 * @property CarbonImmutable|null $signed_at
 * @property CarbonImmutable|null $discarded_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Job|null $job
 * @property-read Person|null $person
 */
final class Paper extends Model
{
    use BelongsToCompany, HasUuids;

    public const string DISCARDED = 'paper_discarded';

    public const string LOCKED = 'paper_locked';

    /** Rozepsaný: jde upravit i zahodit. */
    public const string DRAFT = 'draft';

    /** Podepsala ho aspoň jedna strana, čeká na zbylé; obsah je zamčený. */
    public const string PARTLY_SIGNED = 'partly_signed';

    public const string SIGNED = 'signed';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['version' => 'integer', 'locked_at' => 'immutable_datetime', 'signed_at' => 'immutable_datetime', 'discarded_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    /**
     * Rozepsaný dokument pod zámkem s verzí, kterou volající viděl; konflikt verze má přednost před pravidly.
     *
     * @throws Rejection zahozený nebo zamčený dokument
     * @throws ConflictException
     * @throws ModelNotFoundException
     */
    public static function forChange(string $id, int $expectedVersion): self
    {
        $paper = LockedAggregate::find(self::class, $id);
        AggregateVersion::expect($paper, $expectedVersion);
        if ($paper->discarded_at !== null) {
            throw new Rejection(self::DISCARDED, 'Zahozený dokument se už nemění.');
        }
        if ($paper->locked_at !== null) {
            throw new Rejection(self::LOCKED, 'Dokument, který už někdo podepsal, se nemění. Změna je nový dokument.');
        }

        return $paper;
    }

    /** @return BelongsTo<Job, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(Job::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** Zákazník, pro kterého dokument je: přímo člověk, nebo zákazník zakázky. */
    public function customer(): ?Person
    {
        return $this->job_id === null ? $this->person : $this->job?->customer;
    }

    /** Rozepsaný, zčásti podepsaný, nebo podepsaný; zahozený se nečte. */
    public function state(): string
    {
        return match (true) {
            $this->signed_at !== null => self::SIGNED,
            $this->locked_at !== null => self::PARTLY_SIGNED,
            default => self::DRAFT,
        };
    }

    /** @return HasMany<PaperVersion, $this> verze od první */
    public function versions(): HasMany
    {
        return $this->hasMany(PaperVersion::class)->orderBy('number');
    }

    /** Poslední verze obsahu; dokument bez verze akce nezaloží. */
    public function latestVersion(): PaperVersion
    {
        return $this->versions()->reorder('number', 'desc')->firstOrFail();
    }

    /**
     * Událost s vazbou na zakázku nebo člověka, bez názvu a obsahu (ADR 0040), a výsledek akce.
     *
     * @param  class-string<EventType>  $event
     * @param  array<string, mixed>  $payload
     * @return array{paper_id: string, version: int}
     */
    public function recorded(ActionContext $context, string $event, array $payload = []): array
    {
        $context->record($event, $this->id, ['job_id' => $this->job_id, 'person_id' => $this->person_id, ...$payload]);

        return ['paper_id' => $this->id, 'version' => $this->version];
    }
}
