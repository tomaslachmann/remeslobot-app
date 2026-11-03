<?php

namespace App\Domain\Users\Methods\Phone;

use App\Domain\Sms\SmsSender;
use App\Domain\Users\SignIn\SignInRejected;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Kód z SMS pro přihlášení a ověření telefonu (#13). V databázi jsou jen otisky čísla
 * a kódu. Pět špatných pokusů zamkne číslo na 15 minut; během zámku neprojde ani
 * správný kód a nový kód nejde poslat. Kód jde jen na mobilní čísla z povolených regionů
 * a na jedno číslo jich za 24 hodin odejde nejvýš `sign_in.limits.codes_per_phone_per_day`.
 */
final class PhoneCodes
{
    // Moje rozhodnutí (implementace), čeká na zakladatele (#13): délka a platnost kódu, odstup nového kódu.
    public const int DIGITS = 6;

    public const int VALID_SECONDS = 600;

    public const int RESEND_SECONDS = 60;

    // Ze zadání #13: pět špatných pokusů zamkne číslo na 15 minut.
    public const int MAX_FAILED_ATTEMPTS = 5;

    public const int LOCK_SECONDS = 900;

    private const int DAY_SECONDS = 86400;

    public function __construct(private readonly SmsSender $sms) {}

    /**
     * @param  string  $phone  číslo v E.164
     *
     * @throws SignInRejected nepodporované nebo zamčené číslo, kód poslaný před chvílí, denní strop čísla
     */
    public function send(string $phone): void
    {
        PhoneNumbers::assertTextable($phone);
        $phoneHash = $this->hash('phone', $phone);
        $code = str_pad((string) random_int(0, 10 ** self::DIGITS - 1), self::DIGITS, '0', STR_PAD_LEFT);

        DB::transaction(function () use ($phoneHash, $code) {
            $row = $this->lock($phoneHash, create: true);
            $this->assertUnlocked($row);
            $sentAt = self::time($row->sent_at);
            if ($sentAt !== null && ($wait = self::secondsUntil($sentAt->addSeconds(self::RESEND_SECONDS))) > 0) {
                throw SignInRejected::tooSoon($wait);
            }
            $window = self::time($row->sent_window_start);
            $fresh = $window === null || self::secondsUntil($window->copy()->addSeconds(self::DAY_SECONDS)) <= 0;
            $sent = $fresh || ! is_numeric($row->sent_count) ? 0 : (int) $row->sent_count;
            if ($window !== null && ! $fresh && $sent >= self::dailyLimit()) {
                throw SignInRejected::dailyLimit(self::secondsUntil($window->addSeconds(self::DAY_SECONDS)));
            }
            DB::table('sign_in_codes')->where('id', $row->id)->update([
                'sent_count' => $sent + 1,
                'sent_window_start' => $fresh ? now() : $window,
                'code_hash' => $this->hash('code', $phoneHash.':'.$code),
                'expires_at' => now()->addSeconds(self::VALID_SECONDS),
                'sent_at' => now(),
                'failed_attempts' => $this->failedAttempts($row),
                'locked_until' => null,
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
    public function verify(string $phone, string $code, Closure $then): mixed
    {
        $phoneHash = $this->hash('phone', $phone);
        /** @var array{0: SignInRejected}|array{0: null, 1: T} $outcome */
        $outcome = DB::transaction(function () use ($phoneHash, $code, $then) {
            $row = $this->lock($phoneHash, create: false);
            if ($row === null) {
                return [SignInRejected::invalidCode()];
            }
            $this->assertUnlocked($row);
            $valid = is_string($row->code_hash) && self::time($row->expires_at)?->isFuture() === true
                && hash_equals($row->code_hash, $this->hash('code', $phoneHash.':'.$code));
            if (! $valid) {
                return [$this->fail($row)];
            }
            $result = $then();
            DB::table('sign_in_codes')->where('id', $row->id)->delete();

            return [null, $result];
        });

        return $outcome[0] === null ? $outcome[1] : throw $outcome[0];
    }

    private function fail(stdClass $row): SignInRejected
    {
        $failed = $this->failedAttempts($row) + 1;
        $locked = $failed >= self::MAX_FAILED_ATTEMPTS;
        DB::table('sign_in_codes')->where('id', $row->id)->update([
            'failed_attempts' => $locked ? 0 : $failed,
            'locked_until' => $locked ? now()->addSeconds(self::LOCK_SECONDS) : null,
            'code_hash' => $locked ? null : $row->code_hash,
            'updated_at' => now(),
        ]);

        return $locked ? SignInRejected::locked(self::LOCK_SECONDS) : SignInRejected::invalidCode();
    }

    /** Po vypršení zámku se počítá od nuly. */
    private function failedAttempts(stdClass $row): int
    {
        return $row->locked_until !== null || ! is_numeric($row->failed_attempts) ? 0 : (int) $row->failed_attempts;
    }

    private function assertUnlocked(stdClass $row): void
    {
        $lockedUntil = self::time($row->locked_until);
        if ($lockedUntil !== null && ($wait = self::secondsUntil($lockedUntil)) > 0) {
            throw SignInRejected::locked($wait);
        }
    }

    private static function dailyLimit(): int
    {
        $limit = config('sign_in.limits.codes_per_phone_per_day');

        return is_numeric($limit) ? (int) $limit : 0;
    }

    private static function time(mixed $value): ?Carbon
    {
        return is_string($value) ? Carbon::parse($value) : null;
    }

    private static function secondsUntil(Carbon $time): int
    {
        return (int) ceil(now()->diffInSeconds($time, false));
    }

    /** @return ($create is true ? stdClass : stdClass|null) */
    private function lock(string $phoneHash, bool $create): ?stdClass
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
        $key = config('app.key');

        return hash_hmac('sha256', "{$purpose}:{$value}", is_string($key) ? $key : '');
    }
}
