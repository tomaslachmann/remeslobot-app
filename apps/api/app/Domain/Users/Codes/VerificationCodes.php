<?php

namespace App\Domain\Users\Codes;

use App\Domain\Users\Codes\Channels\CodeChannel;
use App\Domain\Users\Codes\Channels\CodeChannels;
use App\Domain\Users\SignIn\SignInOrigin;
use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\SignInSettings;
use App\Support\Codes\DailyCap;
use App\Support\Codes\OneTimeCode;
use App\Support\Database\Transaction;
use App\Support\Time\DatabaseTime;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Jednorázový kód, který ověří adresu člověka před přihlášením (#13, #210): telefon v SMS, e-mail v e-mailu.
 * Kanál ({@see CodeChannel}) dodá tvar adresy, odeslání a stropy, jádro se podle něj nevětví. V databázi jsou jen
 * otisky adresy a kódu; otisk adresy nese i jméno kanálu, takže kód ani zámek mezi kanály neplatí.
 *
 * Délka, platnost a odstup kódu jsou v `sign_in.code` (rozhodnutí zakladatele v #13). Platnost běží od odeslání a od
 * každého dalšího správného opsání, po kterém ještě něco chybí (souhlasy, doklad o e-mailu), nejvýš `code.max_seconds`
 * od odeslání (rozhodnutí orchestrátora, #210). Špatné kódy zamykají
 * {@see CodeLocks}; během zámku neprojde ani správný kód a nový kód nejde poslat. Na jednu adresu odejde za 24 hodin
 * nejvýš `sign_in.limits.codes_per_phone_per_day` kódů; všechny kódy kanálu hlídá globální denní strop ({@see DailyCap}).
 */
final readonly class VerificationCodes
{
    private const int DAY_SECONDS = 86400;

    public function __construct(private CodeChannels $channels, private CodeLocks $locks) {}

    /**
     * Co aplikace potřebuje vědět o poslaném kódu: počet číslic, platnost a odstup dalšího kódu v sekundách.
     *
     * @return array{code_length: int, expires_in: int, resend_after: int}
     */
    public static function terms(): array
    {
        return [
            'code_length' => SignInSettings::positive('code.digits'),
            'expires_in' => SignInSettings::positive('code.valid_seconds'),
            'resend_after' => SignInSettings::positive('code.resend_seconds'),
        ];
    }

    /**
     * @throws SignInRejected neplatná, nepodporovaná nebo zamčená adresa, kód poslaný před chvílí, denní strop adresy či platformy, kód neodešel
     */
    public function send(string $channelName, string $address, SignInOrigin $origin): void
    {
        $channel = $this->channels->get($channelName);
        $address = $channel->normalize($address);
        $channel->assertReachable($address);
        $addressHash = $this->addressHash($channel, $address);
        $code = OneTimeCode::generate(SignInSettings::positive('code.digits'));

        $capped = false;
        try {
            $this->store($channel, $addressHash, $code, $origin, $capped);
        } catch (SignInRejected $rejected) {
            // Upozornění na strop až po rollbacku: jeho značku by transakce vrátila a log by se psal při každém odmítnutí.
            if ($capped) {
                $channel->dailyCap()->alert();
            }

            throw $rejected;
        }

        try {
            $channel->send($address, $code);
        } catch (SignInRejected $rejected) {
            $this->discard($addressHash, $code);

            throw $rejected;
        }
    }

    /**
     * Ověří kód a v téže transakci provede `$then` s adresou v jednom zápisu. Kód se spotřebuje, jen když `$then`
     * projde; když ho `$then` odmítne, kód platí dál (s obnovenou platností, jeho zápisy se vrátí) a pokus se nepočítá
     * jako špatný. Špatný pokus se
     * zapíše (transakce se commitne) a teprve pak se hodí výjimka.
     *
     * @template T
     *
     * @param  Closure(string): T  $then
     * @return T
     *
     * @throws SignInRejected neplatná adresa, špatný či prošlý kód nebo zamčená adresa
     *
     * @param-immediately-invoked-callable $then
     */
    public function verify(string $channelName, string $address, string $code, SignInOrigin $origin, Closure $then): mixed
    {
        $channel = $this->channels->get($channelName);
        $address = $channel->normalize($address);
        $addressHash = $this->addressHash($channel, $address);
        /** @var array{0: SignInRejected}|array{0: null, 1: T} $outcome */
        $outcome = Transaction::run(function () use ($address, $addressHash, $code, $origin, $then) {
            $row = $this->row($addressHash, create: false);
            if ($row === null) {
                return [SignInRejected::invalidCode()];
            }
            $locks = $this->locks->acquire($this->lockKeys($addressHash, $origin));
            $this->locks->assertUnlocked($locks);
            $valid = DatabaseTime::parse($row->expires_at)?->isFuture() === true
                && OneTimeCode::matches(is_string($row->code_hash) ? $row->code_hash : null, 'code', $addressHash.':'.$code);
            if (! $valid) {
                [$rejection, $invalidateCode] = $this->locks->fail($locks);
                if ($invalidateCode) {
                    // Zámek pro všechny zneplatní i poslaný kód.
                    DB::table('sign_in_codes')->where('id', $row->id)->update(['code_hash' => null, 'updated_at' => now()]);
                }

                return [$rejection];
            }
            try {
                // Vlastní (vnořená) transakce: odmítnutí vrátí zápisy `$then`, obnovená platnost kódu zůstane.
                $result = Transaction::run(fn () => $then($address));
            } catch (SignInRejected $rejected) {
                $this->renew($row);

                return [$rejected];
            }
            DB::table('sign_in_codes')->where('id', $row->id)->delete();
            $this->locks->clear($locks);

            return [null, $result];
        });

        return $outcome[0] === null ? $outcome[1] : throw $outcome[0];
    }

    /** Po správném opsání běží platnost znovu, ale nikdy za strop od odeslání. */
    private function renew(stdClass $row): void
    {
        $sentAt = DatabaseTime::parse($row->sent_at) ?? throw new LogicException('Platný kód bez času odeslání.');
        $until = now()->toImmutable()->addSeconds(SignInSettings::positive('code.valid_seconds'))
            ->min($sentAt->addSeconds(SignInSettings::positive('code.max_seconds')));
        DB::table('sign_in_codes')->where('id', $row->id)->update(['expires_at' => $until, 'updated_at' => now()]);
    }

    /**
     * Zapíše otisk nového kódu po kontrolách adresy a stropů; `$capped` řekne, že odmítl globální strop.
     *
     * @throws SignInRejected
     */
    private function store(CodeChannel $channel, string $addressHash, string $code, SignInOrigin $origin, bool &$capped): void
    {
        Transaction::run(function () use ($channel, $addressHash, $code, $origin, &$capped) {
            $row = $this->row($addressHash, create: true) ?? throw new LogicException('Záznam kódu chybí.');
            $this->locks->assertUnlocked($this->locks->acquire($this->lockKeys($addressHash, $origin)));
            $now = now()->toImmutable();
            $sentAt = DatabaseTime::parse($row->sent_at);
            if ($sentAt !== null && ($wait = DatabaseTime::secondsUntil($sentAt->addSeconds(SignInSettings::positive('code.resend_seconds')), $now)) > 0) {
                throw SignInRejected::tooSoon($wait);
            }
            $window = DatabaseTime::parse($row->sent_window_start);
            $fresh = $window === null || DatabaseTime::secondsUntil($window->copy()->addSeconds(self::DAY_SECONDS), $now) <= 0;
            $sent = $fresh || ! is_numeric($row->sent_count) ? 0 : (int) $row->sent_count;
            if ($window !== null && ! $fresh && $sent >= SignInSettings::positive('limits.codes_per_phone_per_day')) {
                throw $channel->addressLimitReached(DatabaseTime::secondsUntil($window->addSeconds(self::DAY_SECONDS), $now));
            }
            // Globální strop až po všech kontrolách adresy a v transakci: zápočet vrátí rollback, počítá se jen kód, který odejde.
            $cap = $channel->dailyCap();
            if (! $cap->take()) {
                $capped = true;

                throw SignInRejected::rateLimited($cap->retryAfter());
            }
            DB::table('sign_in_codes')->where('id', $row->id)->update([
                'sent_count' => $sent + 1,
                'sent_window_start' => $fresh ? $now : $window,
                'code_hash' => $this->codeHash($addressHash, $code),
                'expires_at' => $now->addSeconds(SignInSettings::positive('code.valid_seconds')),
                'sent_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    /**
     * Zruší kód, který jistě neodešel: nový jde poslat hned a do denního počtu adresy se nepočítá. Novější kód téže
     * adresy nechá být. Zápočet do globálního stropu zůstává, chrání před opakováním proti nefunkčnímu poskytovateli.
     */
    private function discard(string $addressHash, string $code): void
    {
        DB::table('sign_in_codes')->where('address_hash', $addressHash)->where('code_hash', $this->codeHash($addressHash, $code))
            ->decrement('sent_count', 1, ['code_hash' => null, 'expires_at' => null, 'sent_at' => null, 'updated_at' => now()]);
    }

    /**
     * Klíče zámku pro adresu člověka (rozhodnutí zakladatele v #13): adresa člověka + IP adresa a adresa člověka +
     * zařízení ji zamknou jen pro daný původ a úspěch je vynuluje; pojistka na samotnou adresu člověka ji
     * zamkne pro všechny a zneplatní poslaný kód.
     *
     * @return list<LockKey>
     */
    private function lockKeys(string $addressHash, SignInOrigin $origin): array
    {
        $lock = SignInSettings::positive('lock.seconds');
        $origins = ['address:'.$origin->address];
        if ($origin->deviceId !== null) {
            $origins[] = 'device:'.strtolower($origin->deviceId);
        }
        $keys = [new LockKey(OneTimeCode::hash('lock', $addressHash), SignInSettings::positive('lock.phone_attempts'),
            SignInSettings::positive('lock.phone_window_seconds'), $lock, resetOnSuccess: false, invalidatesCode: true)];
        foreach ($origins as $suffix) {
            $keys[] = new LockKey(OneTimeCode::hash('lock', $addressHash.':'.$suffix), SignInSettings::positive('lock.attempts'),
                SignInSettings::positive('lock.window_seconds'), $lock, resetOnSuccess: true, invalidatesCode: false);
        }

        return $keys;
    }

    private function row(string $addressHash, bool $create): ?stdClass
    {
        if ($create) {
            DB::table('sign_in_codes')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'address_hash' => $addressHash, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $row = DB::table('sign_in_codes')->where('address_hash', $addressHash)->lockForUpdate()->first();

        return $row instanceof stdClass ? $row : null;
    }

    private function addressHash(CodeChannel $channel, string $address): string
    {
        return OneTimeCode::hash($channel->name(), $address);
    }

    private function codeHash(string $addressHash, string $code): string
    {
        return OneTimeCode::hash('code', $addressHash.':'.$code);
    }
}
