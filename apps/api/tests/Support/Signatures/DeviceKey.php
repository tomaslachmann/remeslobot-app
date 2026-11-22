<?php

namespace Tests\Support\Signatures;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\Actions\RegisterSigningKey;
use App\Domain\Users\Actions\SignOutDevice;
use Illuminate\Support\Str;
use LogicException;
use OpenSSLAsymmetricKey;

/**
 * Skutečný klíč zařízení v testu: pár P-256 jako ze Secure Enclave nebo Keystore, veřejný klíč
 * v tvaru, který telefon registruje, a podpis v tvaru, který telefon posílá. Nic z ověření se
 * v testech nepředstírá.
 */
final readonly class DeviceKey
{
    private function __construct(
        private OpenSSLAsymmetricKey $private,
        public string $public,
        public string $deviceId,
    ) {}

    public static function generate(string $deviceId = ''): self
    {
        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = $private === false ? false : openssl_pkey_get_details($private);
        if ($private === false || $details === false) {
            throw new LogicException('Testovací klíč P-256 nejde vytvořit.');
        }

        return new self($private, self::base64Der((string) $details['key']), $deviceId === '' ? (string) Str::uuid7() : $deviceId);
    }

    /** Vytvoří klíč a zaregistruje ho na novém zařízení uživatele. */
    public static function registeredFor(string $userId): self
    {
        return self::generate()->registerFor($userId);
    }

    /** Zaregistruje tento klíč na jeho zařízení (`deviceId`) uživatele `$userId`. */
    public function registerFor(string $userId): self
    {
        $result = app(Actions::class)->run(Actor::user($userId), new RegisterSigningKey($this->deviceId, 'ios', null, $this->public));
        if (! $result->ok()) {
            throw new LogicException('Testovací klíč nejde zaregistrovat: '.$result->reason);
        }

        return $this;
    }

    /** Tentýž pár klíčů na jiném zařízení, třeba po přeinstalaci, kdy klíč zůstane v klíčence telefonu. */
    public function onDevice(string $deviceId): self
    {
        return new self($this->private, $this->public, $deviceId);
    }

    public function sign(string $message): string
    {
        openssl_sign($message, $signature, $this->private, OPENSSL_ALGO_SHA256);

        return base64_encode((string) $signature);
    }

    public function revoke(string $userId): void
    {
        app(Actions::class)->run(Actor::user($userId), new SignOutDevice($this->deviceId));
    }

    private static function base64Der(string $pem): string
    {
        return str_replace(["\n", '-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----'], '', $pem);
    }
}
