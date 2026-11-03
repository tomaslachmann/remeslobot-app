<?php

namespace App\Domain\Users\Console;

use App\Domain\Users\AccessTokens;
use App\Domain\Users\SignInSettings;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Retence záznamů přihlášení (ADR 0040, #13): smaže kódy z SMS, zámky a nonce, na které se
 * `sign_in.retention_hours` nesáhlo (rozhodnutí zakladatele v #13: 24 h). Zámek, který ještě
 * platí, zůstane. Smaže i tokeny vypršelé nečinností a jejich zařízení s push tokenem.
 */
final class PruneSignInRecordsCommand extends Command
{
    protected $signature = 'sign-in:prune';

    protected $description = 'Smaže staré kódy z SMS a nonce pro přihlášení.';

    public function handle(AccessTokens $tokens): int
    {
        $before = now()->subHours(SignInSettings::positive('retention_hours'));
        $codes = DB::table('sign_in_codes')->where('updated_at', '<', $before)->delete();
        $locks = DB::table('sign_in_locks')->where('updated_at', '<', $before)
            ->where(fn (Builder $query) => $query->whereNull('locked_until')->orWhere('locked_until', '<', now()))
            ->delete();
        $nonces = DB::table('sign_in_nonces')->where('expires_at', '<', $before)->delete();
        $devices = $tokens->pruneIdle();
        $this->info("Smazáno kódů: {$codes}, zámků: {$locks}, nonce: {$nonces}, nečinných zařízení: {$devices}.");

        return self::SUCCESS;
    }
}
