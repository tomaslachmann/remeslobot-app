<?php

namespace App\Domain\Users\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Retence záznamů přihlášení (ADR 0040, #13): smaže kódy z SMS a nonce, na které se
 * `sign_in.retention_hours` nesáhlo. Kód se zámkem, který ještě platí, zůstane.
 * Moje rozhodnutí (implementace), čeká na zakladatele: 24 hodin.
 */
final class PruneSignInRecordsCommand extends Command
{
    protected $signature = 'sign-in:prune';

    protected $description = 'Smaže staré kódy z SMS a nonce pro přihlášení.';

    public function handle(): int
    {
        $hours = config('sign_in.retention_hours');
        $before = now()->subHours(is_numeric($hours) ? (int) $hours : 24);
        $codes = DB::table('sign_in_codes')->where('updated_at', '<', $before)
            ->where(fn (Builder $query) => $query->whereNull('locked_until')->orWhere('locked_until', '<', now()))
            ->delete();
        $nonces = DB::table('sign_in_nonces')->where('expires_at', '<', $before)->delete();
        $this->info("Smazáno kódů: {$codes}, nonce: {$nonces}.");

        return self::SUCCESS;
    }
}
