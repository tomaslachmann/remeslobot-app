<?php

namespace App\Domain\Users;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\Actions\IssueAccessToken;
use App\Domain\Users\Actions\SignOutDevice;
use App\Domain\Users\SignIn\SignInRejected;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Přístupové tokeny mobilní aplikace (Bearer). Moje rozhodnutí (implementace), čeká na
 * zakladatele (#13): token nemá expiraci ani rozsah; platí do odhlášení, nebo do nového
 * přihlášení na stejném zařízení. Token je náhodný řetězec s předponou `rb_`;
 * server drží jen jeho SHA-256. Uživatele k tokenu najde jen úzká funkce
 * `find_user_id_by_access_token` (vrací jen ID), vše ostatní běží pod RLS uživatele.
 */
final readonly class AccessTokens
{
    public const string PREFIX = 'rb_';

    public function __construct(private Actions $actions) {}

    /**
     * Vydá token pro zařízení; volá se v `UserContext::run` uživatele.
     *
     * @throws SignInRejected zařízení patří jinému uživateli
     */
    public function issue(string $userId, DeviceInfo $device): string
    {
        $token = self::PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $result = $this->actions->run(Actor::user($userId), new IssueAccessToken((string) Str::uuid7(), $device->id, $device->platform->value, self::hash($token)));
        if (! $result->ok()) {
            throw SignInRejected::fromResult($result);
        }

        return $token;
    }

    /** ID uživatele platného (nezneplatněného) tokenu, nebo null. */
    public function userId(string $token): ?string
    {
        if (! str_starts_with($token, self::PREFIX)) {
            return null;
        }
        $userId = DB::scalar('select public.find_user_id_by_access_token(?)', [self::hash($token)]);

        return is_string($userId) ? $userId : null;
    }

    /** Odhlášení tokenem; volá se v `UserContext::run` jeho uživatele. */
    public function revoke(string $userId, string $token): void
    {
        $this->actions->run(Actor::user($userId), new SignOutDevice(self::hash($token)));
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
