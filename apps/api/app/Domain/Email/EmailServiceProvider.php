<?php

namespace App\Domain\Email;

use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\Drivers\EmailDrivers;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\Drivers\Ses\SesEmailSender;
use AsyncAws\Ses\SesClient;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use LogicException;

/** Port e-mailu (#244): ovladač z registru podle `email.driver` (`fake`, nebo `ses` přes Amazon SES, #2005). */
final class EmailServiceProvider extends ServiceProvider
{
    /** Ovladače e-mailu se registrují pod tímto tagem. */
    public const string DRIVERS = 'email.drivers';

    public function register(): void
    {
        // Jedna instance: fake si pamatuje odeslané e-maily pro testy.
        $this->app->singleton(FakeEmailSender::class);
        // Klienta SES sestaví až první odeslání; test ho nahradí klientem nad falešným HTTP.
        $this->app->singleton(SesClient::class, fn (): SesClient => SesEmailSender::client());
        $this->app->singleton(SesEmailSender::class, fn (Application $app): SesEmailSender => new SesEmailSender(fn (): SesClient => $app->make(SesClient::class)));
        $this->app->tag([FakeEmailSender::class, SesEmailSender::class], self::DRIVERS);
        EmailDrivers::bind($this->app, self::DRIVERS);
        $this->app->singleton(EmailDriver::class, fn (Application $app): EmailDriver => $app->make(EmailDrivers::class)->get(self::driverName()));
    }

    /**
     * Neznámý `EMAIL_DRIVER` shodí start aplikace srozumitelnou hláškou (i příkazy při nasazení), ne až první sestavení
     * registru odeslání: ten skládá odeslání všech kanálů, takže by překlep tiše zastavil i SMS a výlohu.
     *
     * @throws LogicException
     */
    public function boot(): void
    {
        $drivers = $this->app->make(EmailDrivers::class);
        if ($drivers->find(self::driverName()) === null) {
            throw new LogicException(sprintf('EMAIL_DRIVER „%s“ není ovladač e-mailu; známé: %s.', self::driverName(), implode(', ', $drivers->names())));
        }
    }

    private static function driverName(): string
    {
        $driver = config('email.driver');

        return is_string($driver) ? $driver : '';
    }
}
