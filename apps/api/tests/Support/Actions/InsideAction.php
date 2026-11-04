<?php

namespace Tests\Support\Actions;

use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Zápis jako uvnitř akce firmy, kterou test nemá (ruční řádek záznamu příkazu, budoucí výmaz
 * firmy): aplikační role v kontextu firmy a příznak `app.in_action`, který RLS u zápisů žádá.
 * Příznak po úspěchu vrátí sám, po chybě ho vrátí rollback.
 */
final class InsideAction
{
    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function run(string $companyId, Closure $write): mixed
    {
        return CompanyContext::run($companyId, function () use ($companyId, $write) {
            DB::select("select set_config('app.in_action', ?, true)", [strtolower($companyId)]);
            $result = $write();
            // Jen po úspěchu, jako `TransactionContext::run`: při chybě SQL příznak vrátí rollback
            // (transakce nebo savepointu); dotaz ve `finally` by na přerušené transakci spadl
            // s 25P02 a původní chybu schoval.
            DB::select("select set_config('app.in_action', '', true)");

            return $result;
        });
    }
}
