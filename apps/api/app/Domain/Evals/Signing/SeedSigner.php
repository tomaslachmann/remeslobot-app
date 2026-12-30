<?php

namespace App\Domain\Evals\Signing;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Users\Actions\RegisterSigningKey;
use App\Domain\Users\Actions\SignOutDevice;
use App\Domain\Users\Platform;
use Closure;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Podpis řemeslníka ze seedu (evaly i ukázková firma) běžnou cestou (ADR 0038): jednorázové zařízení s klíčem P-256, které se po práci odhlásí.
 * Ověření podpisu se nepředstírá, takže seed nezapíše nic, co by aplikace bez podpisu odmítla.
 */
final readonly class SeedSigner
{
    public function __construct(private Actions $actions) {}

    /**
     * Pustí `$work` s funkcí, která podepíše zprávu klíčem zařízení uživatele `$userId`.
     *
     * @template T
     *
     * @param  Closure(Closure(string): string): T  $work
     * @return T
     *
     * @param-immediately-invoked-callable $work
     */
    public function during(string $userId, Closure $work): mixed
    {
        $private = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $details = $private === false ? false : openssl_pkey_get_details($private);
        if ($private === false || ! is_string($details['key'] ?? null)) {
            throw new RuntimeException('Podpisový klíč seedu nejde vytvořit.');
        }
        $deviceId = (string) Str::uuid7();
        $public = str_replace(["\n", '-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----'], '', $details['key']);
        self::ok($this->actions->run(Actor::user($userId), new RegisterSigningKey($deviceId, Platform::Ios->value, null, $public)));

        try {
            return $work(function (string $message) use ($private): string {
                if (! openssl_sign($message, $signature, $private, OPENSSL_ALGO_SHA256) || ! is_string($signature)) {
                    throw new RuntimeException('Seed se nepodařilo podepsat.');
                }

                return base64_encode($signature);
            });
        } finally {
            self::ok($this->actions->run(Actor::user($userId), new SignOutDevice($deviceId)));
        }
    }

    private static function ok(Result $result): void
    {
        if (! $result->ok()) {
            throw new RuntimeException("Podpisové zařízení seedu selhalo: {$result->reason}");
        }
    }
}
