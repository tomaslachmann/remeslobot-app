<?php

namespace App\Domain\Users\SignIn;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Jednorázový nonce pro přihlášení přes Apple a Google (#13): server ho vydá, aplikace ho předá
 * poskytovateli a ten ho vloží do ID tokenu. Při přihlášení se spotřebuje, takže tentýž
 * ID token podruhé neprojde. V databázi je jen otisk.
 */
final class SignInNonces
{
    public function issue(): string
    {
        $nonce = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $seconds = config('sign_in.nonce_seconds');
        DB::table('sign_in_nonces')->insert([
            'id' => (string) Str::uuid7(), 'nonce_hash' => hash('sha256', $nonce),
            'expires_at' => now()->addSeconds(is_numeric($seconds) ? (int) $seconds : 600), 'created_at' => now(),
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
     * @return T
     *
     * @throws SignInRejected neznámý, prošlý nebo použitý nonce
     */
    public function consume(string $nonce, Closure $then): mixed
    {
        return DB::transaction(function () use ($nonce, $then) {
            $row = DB::table('sign_in_nonces')->where('nonce_hash', hash('sha256', $nonce))
                ->where('expires_at', '>', now())->lockForUpdate()->first();
            if (! $row instanceof stdClass) {
                throw SignInRejected::invalidNonce();
            }
            $result = $then();
            DB::table('sign_in_nonces')->where('id', $row->id)->delete();

            return $result;
        });
    }
}
