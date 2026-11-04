<?php

namespace Tests\Support\Actions;

use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Zápis jako uvnitř akce firmy, kterou test nemá (ruční řádek záznamu příkazu, budoucí výmaz
 * firmy): aplikační role v kontextu firmy a příznak `app.in_action`, který RLS u zápisů žádá.
 * Příznak na konci vrátí, i když `$write` vyhodí výjimku.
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
            try {
                return $write();
            } finally {
                DB::select("select set_config('app.in_action', '', true)");
            }
        });
    }
}
