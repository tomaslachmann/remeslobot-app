<?php

namespace App\Domain\Company;

use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\CompanyScope;
use App\Support\Time\Timezone;
use App\Support\Time\TimezoneCast;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Firma (CONTEXT: Firma). Všechna data patří právě jedné firmě.
 *
 * @property string $id
 * @property string $slug
 * @property string $phone_region
 * @property string $name
 * @property Timezone $timezone
 * @property string $mode
 * @property int $version
 */
final class Company extends Model
{
    use HasUuids;

    public const string DEFAULT_PHONE_REGION = 'CZ';

    protected $guarded = [];

    /**
     * Výchozí hodnoty jsou dostupné i před uložením modelu. Pásmo nemá výchozí hodnotu v databázi;
     * telefonní region ji má kvůli existujícím firmám při migraci.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'timezone' => 'Europe/Prague',
        'phone_region' => self::DEFAULT_PHONE_REGION,
    ];

    /** Firma v aktivním databázovém kontextu. */
    public static function current(): self
    {
        return self::query()->findOrFail(CompanyContext::active());
    }

    protected static function booted(): void
    {
        // Firmu čte jen `CompanyContext::run()` za ni: pod samotným `actingFor()` by ji RLS tiše nevrátila.
        self::addGlobalScope(new CompanyScope('id'));

        // Firmu jde změnit nebo smazat jen v `CompanyContext::run()` za ni samotnou
        // (RLS by jinak jen tiše nic nezměnila).
        $guard = function (self $company): void {
            // Původní ID: změněné ID by jinak prošlo kontrolou a WITH CHECK by ho shodil až v databázi.
            $id = $company->getOriginal('id');

            if (! is_string($id) || strtolower($id) !== CompanyContext::active($company->getConnection()->getName())) {
                throw new LogicException('Firma jde měnit jen ve vlastním kontextu.');
            }
        };

        self::updating($guard);
        self::deleting($guard);
    }

    protected function casts(): array
    {
        return [
            'timezone' => TimezoneCast::class,
            'vat_payer' => 'boolean',
            'version' => 'integer',
        ];
    }
}
