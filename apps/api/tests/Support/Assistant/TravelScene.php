<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Actions;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Location\GeoPoint;
use App\Domain\Routing\Drivers\Fake\FakeRouting;
use App\Domain\Routing\DrivingRoute;
use Tests\Support\Appointments;
use Tests\Support\Jobs;

/**
 * Scéna s cestou řemeslníka (#143): zákazník bydlí v Praze, řemeslník má dílnu u Berouna a jiný zákazník bydlí v Plzni.
 * Z dílny do Prahy je to 20 minut a sekunda (počítá se 21) a zpět půl hodiny, mezi Prahou a Plzní hodina.
 */
final class TravelScene
{
    public const array PRAGUE = [50.0875, 14.4213];

    public const array PILSEN = [49.7384, 13.3736];

    /** Zákazník v Praze a řemeslník s dílnou. */
    public static function prague(int $there = 1201): Appointments
    {
        $scene = Appointments::scene();
        self::site($scene, 'place-prague', self::PRAGUE);
        self::workshop($scene, $there);

        return $scene;
    }

    /**
     * Zakázka scény (nebo `$jobId`) dostane ověřené místo `$placeId` s polohou `$at`.
     *
     * @param  array{float, float}  $at
     */
    public static function site(Appointments $scene, string $placeId, array $at, ?string $jobId = null): void
    {
        $jobId ??= $scene->jobId;
        Appointments::ok(Jobs::run($scene->company, new SetJobSite($jobId, "Adresa {$placeId}", offeredPlaceIds: [$placeId])));
        Appointments::ok(Jobs::run($scene->company, new SetJobSite($jobId, null, $placeId)));
        app(FakeGeocoding::class)->add(new GeocodedPlace($placeId, "Adresa {$placeId}", null, null, null, null, 'CZ', new GeoPoint(...$at)));
    }

    /** Řemeslník scény má dílnu; z ní je to do Prahy `$there` sekund a zpět půl hodiny. */
    public static function workshop(Appointments $scene, int $there = 1201, int $version = 1, float $latitude = 49.95): void
    {
        $workshop = new GeoPoint($latitude, 14.07);
        $prague = new GeoPoint(...self::PRAGUE);
        Appointments::ok(app(Actions::class)->run($scene->tradesman(), new SetHomeBase(new HomeBase('Dílna, Beroun', point: $workshop), $version)));
        app(FakeRouting::class)->answer($workshop, $prague, DrivingRoute::found($there, 30000));
        app(FakeRouting::class)->answer($prague, $workshop, DrivingRoute::found(1800, 30000));
    }

    /** Jiný zákazník má od `$at` domluvené zaměření v Plzni, `$drive` sekund od Prahy. */
    public static function pilsen(Appointments $scene, string $at, int $drive = 3600): void
    {
        $other = $scene->otherCustomer('602333444');
        self::site($other, 'place-pilsen', self::PILSEN);
        $other->agreed(Appointments::slot($at));
        [$prague, $pilsen] = [new GeoPoint(...self::PRAGUE), new GeoPoint(...self::PILSEN)];
        app(FakeRouting::class)->answer($prague, $pilsen, DrivingRoute::found($drive, 93000));
        app(FakeRouting::class)->answer($pilsen, $prague, DrivingRoute::found($drive, 93000));
    }
}
