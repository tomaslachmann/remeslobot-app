<?php

namespace App\Domain\People\Identifiers;

use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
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
 * @property-read string|null $fingerprint otisk adresy ve firmě ({@see IdentifierFingerprint}); `null`, když řádek není načtený celý
 * @property-read IdentifierComplaint|null $complaint
 */
final class PersonIdentifier extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'person_identifiers';

    protected $guarded = [];

    /** Stížnost rozhoduje, jestli na adresu jde psát, proto se načítá vždy s identifikátorem, hromadně jedním dotazem. */
    protected $with = ['complaint'];

    protected function casts(): array
    {
        return ['verified' => 'boolean'];
    }

    /**
     * Stížnost na tuto adresu ve firmě; páruje se jen otiskem, čitelnou adresu záznam nemá.
     *
     * @return HasOne<IdentifierComplaint, $this>
     */
    public function complaint(): HasOne
    {
        return $this->hasOne(IdentifierComplaint::class, 'fingerprint', 'fingerprint');
    }

    /**
     * Identifikátor firmy s otiskem `$fingerprint`. Z otisku se adresa nepřečte, proto spočítá otisk každého: jen pro
     * vzácný signál (stížnost), ne pro příjem zpráv.
     */
    public static function byFingerprint(string $fingerprint): ?self
    {
        return self::query()->without('complaint')->cursor()->first(fn (self $identifier) => $identifier->fingerprint === $fingerprint);
    }

    /** @return Attribute<string|null, never> */
    protected function fingerprint(): Attribute
    {
        return Attribute::get(fn (): ?string => isset($this->attributes['company_id'], $this->attributes['type'], $this->attributes['value_normalized'])
            ? IdentifierFingerprint::of($this->company_id, $this->type, $this->value_normalized)
            : null);
    }

    /**
     * Bez načtené stížnosti nebo bez otisku (řádek načtený jen zčásti) se nečte: zablokovaná adresa by vypadala jako
     * dosažitelná. Stížnost by se mimo kontext firmy donačetla prázdná.
     *
     * @return Attribute<CarbonImmutable|null, never>
     */
    protected function complainedAt(): Attribute
    {
        return Attribute::get(function (): ?CarbonImmutable {
            if (! $this->relationLoaded('complaint') || $this->fingerprint === null) {
                throw new LogicException('Identifikátor nemá načtenou stížnost, takže se neví, jestli na něj jde psát. Načti ho celý dotazem.');
            }

            return $this->complaint?->complained_at;
        })->withoutObjectCaching();
    }
}
