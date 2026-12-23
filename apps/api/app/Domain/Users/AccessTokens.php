<?php

namespace App\Domain\Users;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Proposals\Commands\AccountDeletion\OfferAccountRestore;
use App\Domain\Users\Actions\IssueAccessToken;
use App\Domain\Users\Actions\SignOutDevice;
use App\Domain\Users\Actions\TouchAccessToken;
use App\Domain\Users\Deletion\AccountDeletion;
use App\Domain\Users\Devices\AnnounceNewDevice;
use App\Domain\Users\SignIn\SignInRejected;
use App\Support\Random\RandomToken;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Přístupové tokeny mobilní aplikace (Bearer). Rozhodnutí zakladatele (#13): token vyprší po
 * `sign_in.token.idle_days` dnech nečinnosti a každé použití ho prodlouží; jinak platí do
 * odhlášení nebo do nového přihlášení na stejném zařízení. Token je náhodný řetězec s předponou `rb_`;
 * server drží jen jeho SHA-256. Uživatele k tokenu najde jen úzká funkce
 * `find_user_id_by_access_token` (vrací jen ID), vše ostatní běží pod RLS uživatele.
 */
final readonly class AccessTokens
{
    public const string PREFIX = 'rb_';

    public function __construct(private Actions $actions) {}

    /**
     * Vydá token pro zařízení; volá se v `UserContext::run` uživatele. Nové zařízení vedle jiných
     * oznámí ostatním zařízením až po commitu přihlášení ({@see AnnounceNewDevice}, #515).
     *
     * @throws SignInRejected zařízení patří jinému uživateli
     */
    public function issue(string $userId, DeviceInfo $device): string
    {
        $token = self::PREFIX.RandomToken::urlSafe();
        $tokenId = (string) Str::uuid7();
        $result = $this->actions->run(Actor::user($userId), new IssueAccessToken($tokenId, $device->id, $device->platform->value, self::hash($token)));
        if (! $result->ok()) {
            throw SignInRejected::fromResult($result);
        }
        if (($result->data['announce'] ?? false) === true) {
            dispatch(new AnnounceNewDevice($userId, $device->id, $tokenId, $device->platform->value))->afterCommit();
        }

        // Přihlášení v ochranné lhůtě nabídne obnovení účtu (#323).
        if (AccountDeletion::of($userId)?->restorable() === true) {
            OfferAccountRestore::dispatch($userId, $tokenId)->afterCommit();
        }

        return $token;
    }

    /** ID uživatele tokenu, nebo null; platnost ověří {@see stillActive()} pod RLS uživatele. */
    public function userId(string $token): ?string
    {
        if (! str_starts_with($token, self::PREFIX)) {
            return null;
        }
        $userId = DB::scalar('select public.find_user_id_by_access_token(?)', [self::hash($token)]);

        return is_string($userId) ? $userId : null;
    }

    /**
     * Je token uživatele z kontextu ještě platný? Platný token prodlouží zápisem použití,
     * nejvýš jednou za `sign_in.token.touch_seconds`. Volá se v `UserContext::run` jeho uživatele.
     */
    public function stillActive(string $userId, string $token): bool
    {
        $lastUsed = DB::table('access_tokens')->where('token_hash', self::hash($token))->value('last_used_at');
        if (! is_string($lastUsed)) {
            return false;
        }
        $lastUsedAt = Carbon::parse($lastUsed);
        if ($lastUsedAt->lt(now()->subDays(SignInSettings::positive('token.idle_days')))) {
            return false;
        }
        if ($lastUsedAt->lt(now()->subSeconds(SignInSettings::positive('token.touch_seconds')))) {
            $this->actions->run(Actor::user($userId), new TouchAccessToken(self::hash($token)));
        }

        return true;
    }

    /** Odhlášení tokenem; volá se v `UserContext::run` jeho uživatele. */
    public function revoke(string $userId, string $token): void
    {
        $deviceId = $this->deviceId($token);
        if ($deviceId !== null) {
            $this->actions->run(Actor::user($userId), new SignOutDevice($deviceId));
        }
    }

    /** Zařízení, kterému token patří, nebo `null`; volá se v `UserContext::run` jeho uživatele. */
    public function deviceId(string $token): ?string
    {
        $deviceId = DB::table('access_tokens')->where('token_hash', self::hash($token))->value('device_id');

        return is_string($deviceId) ? $deviceId : null;
    }

    /**
     * Retence: smaže tokeny po `sign_in.token.idle_days` nečinnosti a jejich zařízení
     * (i s push tokenem), každé akcí za jeho uživatele. Vrátí počet smazaných zařízení.
     */
    public function pruneIdle(int $limit = 500): int
    {
        $rows = DB::select('select user_id, device_id from public.idle_access_token_devices(?, ?)', [
            now()->subDays(SignInSettings::positive('token.idle_days')), $limit,
        ]);
        $pruned = 0;
        foreach ($rows as $row) {
            $userId = $row instanceof \stdClass ? $row->user_id : null;
            $deviceId = $row instanceof \stdClass ? $row->device_id : null;
            if (is_string($userId) && is_string($deviceId)) {
                UserContext::run($userId, fn () => $this->actions->run(Actor::user($userId), new SignOutDevice($deviceId)));
                $pruned++;
            }
        }

        return $pruned;
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
