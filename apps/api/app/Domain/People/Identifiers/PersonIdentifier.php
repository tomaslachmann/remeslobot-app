<?php

namespace App\Domain\People\Identifiers;

use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Identifikátor člověka (`person_identifiers`, CONTEXT: Identifikátor). Hodnota je
 * normalizovaná podle druhu a ve firmě patří nejvýš jednomu člověku.
 *
 * @property string $id
 * @property string $company_id
 * @property string $person_id
 * @property string $type
 * @property string $value_normalized
 * @property bool $verified
 * @property-read CarbonImmutable|null $complained_at stížnost příjemce u poskytovatele jako na spam (#1594); patří adrese ve firmě ({@see IdentifierComplaint})
 * @property-read Collection<int, IdentifierComplaint> $complaints
 */
final class PersonIdentifier extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'person_identifiers';

    protected $guarded = [];

    /** Stížnost rozhoduje, jestli na adresu jde psát, proto se načítá vždy s identifikátorem, hromadně jedním dotazem. */
    protected $with = ['complaints'];

    protected function casts(): array
    {
        return ['verified' => 'boolean'];
    }

    /**
     * Stížnosti na stejnou hodnotu ve firmě (firmu drží rozsah modelu a RLS). Druh relace neporovnává, porovná ho
     * {@see self::complainedAt()}.
     *
     * @return HasMany<IdentifierComplaint, $this>
     */
    public function complaints(): HasMany
    {
        return $this->hasMany(IdentifierComplaint::class, 'value_normalized', 'value_normalized');
    }

    /**
     * Bez načtených stížností se nečte: donačtení mimo kontext firmy by vrátilo prázdno a zablokovaná adresa by
     * vypadala jako dosažitelná.
     *
     * @return Attribute<CarbonImmutable|null, never>
     */
    protected function complainedAt(): Attribute
    {
        return Attribute::get(function (): ?CarbonImmutable {
            if (! $this->relationLoaded('complaints')) {
                throw new LogicException('Identifikátor nemá načtené stížnosti, takže se neví, jestli na něj jde psát. Načti ho dotazem.');
            }

            return $this->complaints->firstWhere('type', $this->type)?->complained_at;
        })->withoutObjectCaching();
    }
}
