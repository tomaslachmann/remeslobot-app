<?php

namespace App\Domain\Geocoding\Drivers\GooglePlaces;

use App\Domain\Geocoding\PlaceLocation;
use App\Domain\Location\GeoPoint;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Poloha místa v paměti jedné firmy (`geocoded_locations`). Podmínky Google (EEA Service Specific
 * Terms, Places API, ověřeno v #816) dovolují uložit jen `place_id` a dočasně souřadnice, nejvýš
 * 30 po sobě jdoucích kalendářních dnů. Text adresy ani dotaz sem proto nepatří.
 *
 * Technický log (ADR 0035): zapisuje se mimo `Actions::run`, je to jen paměť, kterou jde kdykoli
 * zahodit a znovu získat. Firmu bere z `CompanyContext`; bez ní se nic nečte ani neukládá, takže
 * poloha nemůže přejít k jiné firmě. Selhání paměti nesmí zahodit zaplacenou odpověď Google:
 * zaloguje se bez `place_id` (zpráva chyby databáze ho obsahuje) a pokračuje se bez paměti.
 *
 * @property string $company_id
 * @property string $place_id
 * @property float $latitude
 * @property float $longitude
 */
final class CachedLocation extends Model
{
    use MassPrunable;

    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'geocoded_locations';

    protected $guarded = [];

    /** Platná poloha z paměti firmy, jinak null. Čas bere z databáze, stejně jako zápis. */
    public static function recall(string $placeId): ?PlaceLocation
    {
        $companyId = CompanyContext::current();
        if ($companyId === null) {
            return null;
        }
        try {
            $row = CompanyContext::run($companyId, fn () => self::query()
                ->where('company_id', $companyId)
                ->where('place_id', $placeId)
                ->whereRaw('expires_at > now()')
                ->first());
        } catch (QueryException $e) {
            self::warn($e);

            return null;
        }

        return $row === null ? null : PlaceLocation::of(new GeoPoint($row->latitude, $row->longitude));
    }

    /** Uloží čerstvou polohu z Google; lhůta běží znovu, protože je to nová odpověď. */
    public static function remember(string $placeId, GeoPoint $point, int $days): void
    {
        $companyId = CompanyContext::current();
        if ($companyId === null) {
            return;
        }
        try {
            CompanyContext::run($companyId, fn () => DB::insert(<<<'SQL'
                insert into geocoded_locations (company_id, place_id, latitude, longitude, expires_at)
                values (?, ?, ?, ?, now() + make_interval(days => ?))
                on conflict (company_id, place_id) do update set
                    latitude = excluded.latitude,
                    longitude = excluded.longitude,
                    expires_at = excluded.expires_at
                SQL, [$companyId, $placeId, $point->latitude, $point->longitude, $days]));
        } catch (QueryException $e) {
            self::warn($e);
        }
    }

    /**
     * Maže retenční role: aplikace polohy jiných firem nevidí a mazat nesmí žádné.
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        return self::on(Connections::RETENTION)->whereRaw('expires_at <= now()');
    }

    /** Smaže paměť poloh jedné firmy (výmaz člověka, ADR 0040). Retenční role obchází RLS, proto firma výslovně. */
    public static function forgetCompany(string $companyId): void
    {
        self::on(Connections::RETENTION)->where('company_id', $companyId)->delete();
    }

    private static function warn(QueryException $e): void
    {
        Log::warning('Paměť poloh Google Places selhala.', ['code' => $e->getCode()]);
    }

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }
}
