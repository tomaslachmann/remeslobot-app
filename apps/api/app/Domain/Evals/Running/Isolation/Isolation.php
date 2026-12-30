<?php

namespace App\Domain\Evals\Running\Isolation;

use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\Geocoding;
use App\Domain\Push\SendPush;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\Transports;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\NoHolidays;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;

/**
 * Co eval sada po dobu běhu odstřihne od světa:
 * - joby jdou do prázdné fronty: odeslání zprávy po okně na vrácení, tah ze spouštěče tahů
 *   a další práce, kterou by jinak udělal worker. Tahy, konzumenty událostí i odeslání pouští
 *   eval sám ve svém procesu (případ `turn`);
 * - každý kanál má místo skutečného odeslání {@see EvalTransport}: odchozí zpráva projde
 *   dispečerem ({@see Dispatcher}) jako v produkci, ale nic neodejde;
 * - geocoding je {@see FakeGeocoding} bez mapy, ať je v prostředí jakýkoli ovladač a klíč: adresa
 *   z případu nikdy neodejde ke Googlu (#887). Hlásí výpadek, stejně jako Google bez klíče, takže
 *   Bára adresu uloží neověřenou a domluva pokračuje;
 * - volné časy a lhůty neznají svátky ({@see NoHolidays}): případ má čas relativně k běhu a ve svátek by spadl,
 *   aniž by Bára udělala chybu. Jen `calculate_date` si čte tabulku svátků přímo a svátek dál pojmenuje.
 *
 * Spolu s vlastní databází ({@see EvalDatabase}) tak po evalu nezůstane nic, co by později
 * něco odeslalo nebo spustilo.
 *
 * Mimo izolaci zůstává odesílatel mimo `Transports`, který běží synchronně v konzumentu událostí
 * (konzumenty pouští eval ve svém procesu naostro). Takový zatím není; nový musí jít jobem
 * (prázdná fronta ho zahodí), nebo dostat náhradu pro eval tady, vedle kanálů. Push řemeslníkovi
 * ({@see SendPush}, #245) jde jobem, takže z evalu neodejde.
 */
final readonly class Isolation
{
    public function __construct(private Container $container) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @param-immediately-invoked-callable $work
     */
    public function during(Closure $work): mixed
    {
        $queue = Config::string('queue.default');
        $channels = $this->container->make(Transports::class)->names();
        Config::set('queue.connections.evals', ['driver' => 'null']);
        Config::set('queue.default', 'evals');
        $this->container->instance(Transports::class, new Transports(
            array_map(fn (string $channel) => new EvalTransport($channel), $channels),
            $this->container->make(Channels::class),
        ));
        $geocoding = new FakeGeocoding;
        $geocoding->unavailable();
        $this->container->instance(Geocoding::class, $geocoding);
        $holidays = $this->container->make(HolidayCalendar::class)::class;
        $this->container->instance(HolidayCalendar::class, new NoHolidays);

        try {
            return $work();
        } finally {
            Config::set('queue.default', $queue);
            $this->container->forgetInstance(Transports::class);
            $this->container->forgetInstance(Geocoding::class);
            // `instance` zrušil alias z AppServiceProvider.
            $this->container->forgetInstance(HolidayCalendar::class);
            $this->container->alias($holidays, HolidayCalendar::class);
        }
    }
}
