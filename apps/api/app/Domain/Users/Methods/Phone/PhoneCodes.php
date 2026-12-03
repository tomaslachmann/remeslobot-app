<?php

namespace App\Domain\Users\Methods\Phone;

use App\Domain\Sms\SmsDailyCap;
use App\Domain\Sms\SmsMessage;
use App\Domain\Sms\SmsSender;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\SignInSettings;
use App\Support\Codes\OneTimeCode;
use App\Support\Database\Transaction;
use App\Support\Time\DatabaseTime;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Kód z SMS pro přihlášení a ověření telefonu (#13). V databázi jsou jen otisky čísla a kódu.
 * Délka, platnost a odstup kódu jsou v `sign_in.code` (rozhodnutí zakladatele v #13). Špatné
 * kódy zamykají {@see CodeLocks}; během zámku neprojde ani správný kód a nový kód nejde poslat.
 * Kód jde jen na mobilní čísla z povolených regionů a na jedno číslo jich za 24 hodin odejde
 * nejvýš `sign_in.limits.codes_per_phone_per_day`; všechny kódy platformy hlídá globální denní strop ({@see SmsDailyCap}).
 */
final readonly class PhoneCodes
{
    private const int DAY_SECONDS = 86400;

    public function __construct(private SmsSender $sms, private CodeLocks $locks) {}

    /**
     * @param  string  $phone  číslo v E.164
     *
     * @throws SignInRejected nepodporované nebo zamčené číslo, kód poslaný před chvílí, denní strop čísla či platformy
     */
    public function send(string $phone, SignInOrigin $origin): void
    {
        PhoneNumbers::assertTextable($phone);
        $phoneHash = $this->hash('phone', $phone);
        $digits = SignInSettings::positive('code.digits');
        $code = OneTimeCode::generate($digits);

        $capped = false;
        try {
            $this->store($phoneHash, $code, $origin, $capped);
        } catch (SignInRejected $rejected) {
            // Upozornění na strop až po rollbacku: jeho značku by transakce vrátila a log by se psal při každém odmítnutí.
            if ($capped) {
                SmsDailyCap::alert();
            }

            throw $rejected;
        }

        $this->sms->send(SmsMessage::code($phone, "Kód pro přihlášení do Remeslobota: {$code}"));
    }

    /**
     * Zapíše otisk nového kódu po kontrolách čísla a stropů; `$capped` řekne, že odmítl globální strop.
     *
     * @throws SignInRejected
     */
    private function store(string $phoneHash, string $code, SignInOrigin $origin, bool &$capped): void
    {
        Transaction::run(function () use ($phoneHash, $code, $origin, &$capped) {
            $row = $this->row($phoneHash, create: true) ?? throw new \LogicException('Záznam kódu chybí.');
            $this->locks->assertUnlocked($this->locks->acquire($this->lockKeys($phoneHash, $origin)));
            $now = now()->toImmutable();
            $sentAt = DatabaseTime::parse($row->sent_at);
            if ($sentAt !== null && ($wait = DatabaseTime::secondsUntil($sentAt->addSeconds(SignInSettings::positive('code.resend_seconds')), $now)) > 0) {
                throw SignInRejected::tooSoon($wait);
            }
            $window = DatabaseTime::parse($row->sent_window_start);
            $fresh = $window === null || DatabaseTime::secondsUntil($window->copy()->addSeconds(self::DAY_SECONDS), $now) <= 0;
            $sent = $fresh || ! is_numeric($row->sent_count) ? 0 : (int) $row->sent_count;
            if ($window !== null && ! $fresh && $sent >= SignInSettings::positive('limits.codes_per_phone_per_day')) {
                throw SignInRejected::dailyLimit(DatabaseTime::secondsUntil($window->addSeconds(self::DAY_SECONDS), $now));
            }
            // Globální strop až po všech kontrolách čísla a v transakci: zápočet vrátí rollback, počítá se jen kód, který odejde.
            if (! SmsDailyCap::take()) {
                $capped = true;

                throw SignInRejected::rateLimited(SmsDailyCap::retryAfter());
            }
            DB::table('sign_in_codes')->where('id', $row->id)->update([
                'sent_count' => $sent + 1,
                'sent_window_start' => $fresh ? $now : $window,
                'code_hash' => $this->hash('code', $phoneHash.':'.$code),
                'expires_at' => $now->addSeconds(SignInSettings::positive('code.valid_seconds')),
                'sent_at' => $now,
                'updated_at' => $now,
            ]);
        });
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
     *
     * @param-immediately-invoked-callable $then
     */
    public function verify(string $phone, string $code, SignInOrigin $origin, Closure $then): mixed
    {
        $phoneHash = $this->hash('phone', $phone);
        /** @var array{0: SignInRejected}|array{0: null, 1: T} $outcome */
        $outcome = Transaction::run(function () use ($phoneHash, $code, $origin, $then) {
            $row = $this->row($phoneHash, create: false);
            if ($row === null) {
                return [SignInRejected::invalidCode()];
            }
            $locks = $this->locks->acquire($this->lockKeys($phoneHash, $origin));
            $this->locks->assertUnlocked($locks);
            $valid = DatabaseTime::parse($row->expires_at)?->isFuture() === true
                && OneTimeCode::matches(is_string($row->code_hash) ? $row->code_hash : null, 'code', $phoneHash.':'.$code);
            if (! $valid) {
                [$rejection, $invalidateCode] = $this->locks->fail($locks);
                if ($invalidateCode) {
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

    /**
     * Klíče zámku pro číslo (rozhodnutí zakladatele v #13): číslo + adresa a číslo + zařízení
     * zamknou číslo jen pro daný původ a úspěch je vynuluje; pojistka na samotné číslo ho
     * zamkne pro všechny a zneplatní poslaný kód.
     *
     * @return list<LockKey>
     */
    private function lockKeys(string $phoneHash, SignInOrigin $origin): array
    {
        $lock = SignInSettings::positive('lock.seconds');
        $origins = ['address:'.$origin->address];
        if ($origin->deviceId !== null) {
            $origins[] = 'device:'.strtolower($origin->deviceId);
        }
        $keys = [new LockKey($this->hash('lock', $phoneHash), SignInSettings::positive('lock.phone_attempts'),
            SignInSettings::positive('lock.phone_window_seconds'), $lock, resetOnSuccess: false, invalidatesCode: true)];
        foreach ($origins as $suffix) {
            $keys[] = new LockKey($this->hash('lock', $phoneHash.':'.$suffix), SignInSettings::positive('lock.attempts'),
                SignInSettings::positive('lock.window_seconds'), $lock, resetOnSuccess: true, invalidatesCode: false);
        }

        return $keys;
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
        return OneTimeCode::hash($purpose, $value);
    }
}
