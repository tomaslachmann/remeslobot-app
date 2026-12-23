<?php

namespace App\Domain\Company;

use App\Domain\BusinessRegister\EconomicActivity;
use App\Domain\Company\Details\DetailsSource;
use App\Domain\Company\Details\EconomicActivitiesCast;
use App\Domain\Company\ReducedMode\ReducedModeReason;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\CompanyScope;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use App\Support\Time\TimezoneCast;
use Carbon\CarbonImmutable;
use DateTimeInterface;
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
 * @property string|null $trade
 * @property string|null $region
 * @property string|null $ico
 * @property string|null $dic
 * @property bool $vat_payer
 * @property string $price_basis základ ceny ceníku plátce, jméno modulu z `PriceBases` (#526)
 * @property string|null $legal_form
 * @property string|null $legal_form_name
 * @property list<EconomicActivity>|null $economic_activities
 * @property string|null $registry_entry údaj o zápisu v rejstříku (§ 435 OZ) jako hotová věta k tisku u dodavatele
 * @property DetailsSource|null $registry_entry_source odkud údaj o zápisu je; ručně napsaný registr nepřepíše
 * @property string|null $address_street
 * @property string|null $address_building_number
 * @property string|null $address_city
 * @property string|null $address_postal_code
 * @property string|null $address_country
 * @property DetailsSource|null $details_source
 * @property CarbonImmutable|null $details_confirmed_at
 * @property Timezone $timezone
 * @property CompanyMode $mode
 * @property string|null $mode_reason důvod úsporného režimu ({@see ReducedModeReason}), jen v něm
 * @property CompanyMode|null $previous_mode stav před úsporným režimem, do kterého se firma vrátí
 * @property CarbonImmutable|null $mode_reason_at od kdy důvod úsporného režimu platí
 * @property array<string, string>|null $held_mode_reasons další platné důvody úsporného režimu a od kdy (#320)
 * @property int $version
 */
final class Company extends Model
{
    use HasUuids;

    public const string DEFAULT_PHONE_REGION = 'CZ';

    protected $guarded = [];

    /**
     * Výchozí hodnoty jsou dostupné i před uložením modelu. Pásmo nemá výchozí hodnotu v databázi;
     * telefonní region a stav ji mají i tam (stav `trial` jako v migraci `create_companies_and_memberships`).
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'timezone' => 'Europe/Prague',
        'phone_region' => self::DEFAULT_PHONE_REGION,
        'mode' => CompanyMode::Trial->value,
    ];

    /** Firma v aktivním databázovém kontextu. */
    public static function current(): self
    {
        return self::query()->findOrFail(CompanyContext::active());
    }

    /** Dnešek firmy v jejím časovém pásmu: den, na který patří, co se právě zapisuje. */
    public function today(): LocalDate
    {
        return $this->timezone->localDate(now());
    }

    /** Den firmy, do kterého patří okamžik `$at`, jako interval okamžiků od její půlnoci do další (pro denní stropy). */
    public function dayOf(DateTimeInterface $at): TimeRange
    {
        $date = $this->timezone->localDate($at);

        return $this->timezone->days($date, $date);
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
            'economic_activities' => EconomicActivitiesCast::class,
            'mode' => CompanyMode::class,
            'previous_mode' => CompanyMode::class,
            'mode_reason_at' => 'immutable_datetime',
            'held_mode_reasons' => 'array',
            'details_source' => DetailsSource::class,
            'registry_entry_source' => DetailsSource::class,
            'details_confirmed_at' => 'immutable_datetime',
            'version' => 'integer',
        ];
    }
}
