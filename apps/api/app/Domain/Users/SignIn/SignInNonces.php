<?php

namespace App\Domain\Users\SignIn;

use App\Domain\Users\SignInSettings;
use App\Support\Database\Transaction;
use App\Support\Random\RandomToken;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Jednorázový nonce pro přihlášení přes Apple a Google (#13): server ho vydá, aplikace ho předá
 * poskytovateli a ten ho vloží do ID tokenu. Při přihlášení se spotřebuje, takže tentýž
 * ID token podruhé neprojde. V databázi je jen otisk.
 *
 * Nonce svázaný s hodnotou (`$boundTo`) je doklad o jejím ověření (#210, e-mail): projde jen s toutéž hodnotou.
 */
final class SignInNonces
{
    public function issue(string $boundTo = ''): string
    {
        $nonce = RandomToken::urlSafe();
        $now = now()->toImmutable();
        DB::table('sign_in_nonces')->insert([
            'id' => (string) Str::uuid7(), 'nonce_hash' => self::fingerprint($nonce, $boundTo),
            'expires_at' => $now->addSeconds(SignInSettings::positive('nonce_seconds')), 'created_at' => $now,
        ]);

        return $nonce;
    }

    /**
     * Spotřebuje platný nonce a v téže transakci provede `$then`. Když `$then` hodí (třeba
     * chybí souhlasy), nonce platí dál a aplikace pošle tentýž ID token znovu.
     *
     * @template T
     *
     * @param  Closure(): T  $then
     * @param  SignInRejected|null  $refusal  čím odmítnout místo výchozího `invalid_nonce` (doklad o e-mailu, #210)
     * @return T
     *
     * @throws SignInRejected neznámý, prošlý nebo použitý nonce, nebo svázaný s jinou hodnotou
     *
     * @param-immediately-invoked-callable $then
     */
    public function consume(string $nonce, Closure $then, string $boundTo = '', ?SignInRejected $refusal = null): mixed
    {
        return Transaction::run(function () use ($nonce, $then, $boundTo, $refusal) {
            $row = DB::table('sign_in_nonces')->where('nonce_hash', self::fingerprint($nonce, $boundTo))
                ->where('expires_at', '>', now())->lockForUpdate()->first();
            if (! $row instanceof stdClass) {
                throw $refusal ?? SignInRejected::invalidNonce();
            }
            $result = $then();
            DB::table('sign_in_nonces')->where('id', $row->id)->delete();

            return $result;
        });
    }

    /** Dvojtečka v base64url není, takže se svázaný nonce s nesvázaným nesplete. */
    private static function fingerprint(string $nonce, string $boundTo): string
    {
        return hash('sha256', $boundTo === '' ? $nonce : "{$boundTo}:{$nonce}");
    }
}
