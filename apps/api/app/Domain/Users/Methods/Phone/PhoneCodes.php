<?php

namespace App\Domain\Users\Methods\Phone;

use App\Domain\Sms\SmsSender;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\SignInSettings;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Kód z SMS pro přihlášení a ověření telefonu (#13). V databázi jsou jen otisky čísla a kódu.
 * Délka, platnost a odstup kódu jsou v `sign_in.code` (rozhodnutí zakladatele v #13). Špatné
 * kódy zamykají {@see CodeLocks}; během zámku neprojde ani správný kód a nový kód nejde poslat.
 * Kód jde jen na mobilní čísla z povolených regionů a na jedno číslo jich za 24 hodin odejde
 * nejvýš `sign_in.limits.codes_per_phone_per_day`.
 */
final readonly class PhoneCodes
{
    private const int DAY_SECONDS = 86400;

    public function __construct(private SmsSender $sms, private CodeLocks $locks) {}

    /**
     * @param  string  $phone  číslo v E.164
     *
     * @throws SignInRejected nepodporované nebo zamčené číslo, kód poslaný před chvílí, denní strop čísla
     */
    public function send(string $phone, SignInOrigin $origin): void
    {
        PhoneNumbers::assertTextable($phone);
        $phoneHash = $this->hash('phone', $phone);
        $digits = SignInSettings::positive('code.digits');
        $code = str_pad((string) random_int(0, 10 ** $digits - 1), $digits, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($phoneHash, $code, $origin) {
            $row = $this->row($phoneHash, create: true) ?? throw new \LogicException('Záznam kódu chybí.');
            $this->locks->assertUnlocked($this->locks->acquire($this->lockKeys($phoneHash, $origin)));
            $sentAt = self::time($row->sent_at);
            if ($sentAt !== null && ($wait = self::secondsUntil($sentAt->addSeconds(SignInSettings::positive('code.resend_seconds')))) > 0) {
                throw SignInRejected::tooSoon($wait);
            }
            $window = self::time($row->sent_window_start);
            $fresh = $window === null || self::secondsUntil($window->copy()->addSeconds(self::DAY_SECONDS)) <= 0;
            $sent = $fresh || ! is_numeric($row->sent_count) ? 0 : (int) $row->sent_count;
            if ($window !== null && ! $fresh && $sent >= SignInSettings::positive('limits.codes_per_phone_per_day')) {
                throw SignInRejected::dailyLimit(self::secondsUntil($window->addSeconds(self::DAY_SECONDS)));
            }
            DB::table('sign_in_codes')->where('id', $row->id)->update([
                'sent_count' => $sent + 1,
                'sent_window_start' => $fresh ? now() : $window,
                'code_hash' => $this->hash('code', $phoneHash.':'.$code),
                'expires_at' => now()->addSeconds(SignInSettings::positive('code.valid_seconds')),
                'sent_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->sms->send($phone, "Kód pro přihlášení do Remeslobota: {$code}");
    }

    /**
     * Ověří kód a v téže transakci provede `$then`. Kód se spotřebuje, jen když `$then`
     * projde; když hodí, kód platí dál a pokus se nepočítá jako špatný. Špatný pokus se
     * zapíše (transakce se commitne) a teprve pak se hodí výjimka.
     *
     * @template T
     *
     * @param  Closure(): T  $then
     * @return T
     *
     * @throws SignInRejected špatný či prošlý kód nebo zamčené číslo
     */
    public function verify(string $phone, string $code, SignInOrigin $origin, Closure $then): mixed
    {
        $phoneHash = $this->hash('phone', $phone);
        /** @var array{0: SignInRejected}|array{0: null, 1: T} $outcome */
        $outcome = DB::transaction(function () use ($phoneHash, $code, $origin, $then) {
            $row = $this->row($phoneHash, create: false);
            if ($row === null) {
                return [SignInRejected::invalidCode()];
            }
            $locks = $this->locks->acquire($this->lockKeys($phoneHash, $origin));
            $this->locks->assertUnlocked($locks);
            $valid = is_string($row->code_hash) && self::time($row->expires_at)?->isFuture() === true
                && hash_equals($row->code_hash, $this->hash('code', $phoneHash.':'.$code));
            if (! $valid) {
                [$rejection, $phoneLocked] = $this->locks->fail($locks);
                if ($phoneLocked) {
                    // Zámek pro všechny zneplatní i poslaný kód.
                    DB::table('sign_in_codes')->where('id', $row->id)->update(['code_hash' => null, 'updated_at' => now()]);
                }

                return [$rejection];
            }
            $result = $then();
            DB::table('sign_in_codes')->where('id', $row->id)->delete();
            $this->locks->clear($locks);

            return [null, $result];
        });

        return $outcome[0] === null ? $outcome[1] : throw $outcome[0];
    }

    /** @return array<string, string> druh klíče zámku => otisk */
    private function lockKeys(string $phoneHash, SignInOrigin $origin): array
    {
        $keys = [
            CodeLocks::PHONE => $this->hash('lock', $phoneHash),
            'address' => $this->hash('lock', $phoneHash.':address:'.$origin->address),
        ];
        if ($origin->deviceId !== null) {
            $keys['device'] = $this->hash('lock', $phoneHash.':device:'.strtolower($origin->deviceId));
        }

        return $keys;
    }

    private static function time(mixed $value): ?Carbon
    {
        return is_string($value) ? Carbon::parse($value) : null;
    }

    private static function secondsUntil(Carbon $time): int
    {
        return (int) ceil(now()->diffInSeconds($time, false));
    }

    private function row(string $phoneHash, bool $create): ?stdClass
    {
        if ($create) {
            DB::table('sign_in_codes')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'phone_hash' => $phoneHash, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $row = DB::table('sign_in_codes')->where('phone_hash', $phoneHash)->lockForUpdate()->first();

        return $row instanceof stdClass ? $row : null;
    }

    private function hash(string $purpose, string $value): string
    {
        return hash_hmac('sha256', "{$purpose}:{$value}", Config::string('app.key'));
    }
}
