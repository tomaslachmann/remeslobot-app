<?php

namespace App\Domain\People;

use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Roles\RoleAssignment;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Člověk (CONTEXT: Člověk): kdokoli, s kým řemeslník pracovně jedná, osoba i firma.
 * Kořen agregátu: role a identifikátory k němu patří a mění se jen akcemi modulu.
 *
 * @property string $id
 * @property string $company_id
 * @property PersonKind $kind
 * @property string|null $display_name
 * @property ReplyMode $reply_mode
 * @property int $version
 * @property-read Collection<int, RoleAssignment> $roles
 * @property-read Collection<int, PersonIdentifier> $identifiers
 */
final class Person extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'persons';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => PersonKind::class,
            'reply_mode' => ReplyMode::class,
            'version' => 'integer',
        ];
    }

    /**
     * @return HasMany<RoleAssignment, $this>
     */
    public function roles(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }

    /**
     * @return HasMany<PersonIdentifier, $this>
     */
    public function identifiers(): HasMany
    {
        return $this->hasMany(PersonIdentifier::class);
    }

    /**
     * Iniciála člověka do avataru (vize §15 bod 3, návrh 17a „H“), jediné místo, odkud ji berou
     * obrazovky; `null`, když člověk jméno nemá.
     *
     * TODO(#458): dočasné pravidlo „první písmeno posledního slova jména“; iniciálu, krátké
     * jméno a tvary jména dodá model jako data, kód příjmení ze jména nehádá.
     */
    public function initial(): ?string
    {
        $words = preg_split('/\s+/u', trim((string) $this->display_name), -1, PREG_SPLIT_NO_EMPTY);
        $last = $words === false ? false : end($words);

        return $last === false ? null : mb_strtoupper(mb_substr($last, 0, 1));
    }
}
