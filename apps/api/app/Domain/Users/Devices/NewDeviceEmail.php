<?php

namespace App\Domain\Users\Devices;

use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\EmailMessage;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;

/**
 * E-mail o novém zařízení (#244, k oznámení #515): na e-mail účtu z registrace (`user_emails`), systémovou zprávou
 * Remeslobota ({@see EmailMessage::system()}), ne zprávou firmy. Dojde i tomu, kdo aplikaci na jiném zařízení zrovna
 * neotevře. Uživatel bez e-mailu a ovladač, který nedoručuje, znamenají, že e-mail neodejde; oznámení v rozhovoru
 * a push tím nejsou dotčené. Výsledek odeslání se nesleduje: je to upozornění navíc, ne zpráva, na kterou něco čeká.
 * Texty jsou v `lang/cs/devices.php`.
 */
final readonly class NewDeviceEmail
{
    public function __construct(private EmailDriver $driver) {}

    /** Pošle e-mail uživateli `$userId` o novém zařízení s názvem platformy `$platform` (`null` = bez názvu). */
    public function send(string $userId, ?string $platform): void
    {
        if (! $this->driver->delivers()) {
            return;
        }
        $address = UserContext::run($userId, fn () => DB::table('user_emails')->where('user_id', $userId)->value('email'));
        if (! is_string($address) || $address === '') {
            return;
        }
        $text = $platform !== null
            ? (string) __('devices.new_device.email.text_with_platform', ['platform' => $platform])
            : (string) __('devices.new_device.email.text');

        $this->driver->send(EmailMessage::system($address, (string) __('devices.new_device.email.subject'), $text));
    }
}
