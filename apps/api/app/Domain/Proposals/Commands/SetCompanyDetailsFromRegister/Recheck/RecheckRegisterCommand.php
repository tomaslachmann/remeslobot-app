<?php

namespace App\Domain\Proposals\Commands\SetCompanyDetailsFromRegister\Recheck;

use App\Domain\BusinessRegister\RegisterRejected;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Jednou denně znovu dohledá v registru firmy, které na něj čekají (#209): údaje řečené ručně s IČO, potvrzené
 * nejdéle před `business_register.recheck_days` dny. Firmy najde úzká funkce `register_recheck_companies`, nabídku
 * dělá {@see RegisterRecheck}. „Neodpovídá“ vrací registr i pro nečekanou odpověď k jednomu IČO, proto běh pokračuje
 * další firmou a skončí až po {@see self::MAX_OUTAGES} výpadcích za sebou; selhání jedné firmy nahlásí a jde dál.
 */
final class RecheckRegisterCommand extends Command
{
    /** Tolik výpadků za sebou už není jedno vadné IČO, ale registr, který neodpovídá. */
    private const int MAX_OUTAGES = 5;

    /** Prodleva mezi firmami: nejvýš 400 dotazů za minutu, ARES omezuje provoz nad 500. */
    private const int PAUSE_MS = 150;

    protected $signature = 'companies:recheck-register {--limit=500 : Nejvýš tolik firem v jedné dávce}';

    protected $description = 'Znovu dohledá v registru firmy s ručně řečeným IČO a nabídne převzetí údajů';

    public function handle(RegisterRecheck $recheck): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $since = CarbonImmutable::now()->subDays(max(1, Config::integer('business_register.recheck_days')));
        $failed = false;
        $outages = 0;
        $after = null;

        do {
            /** @var list<object{company_id: string}> $companies */
            $companies = DB::select('select company_id from register_recheck_companies(?, ?, ?)', [$since, $after, $limit]);
            foreach ($companies as $row) {
                $after = $row->company_id;
                try {
                    // Výpadky za sebou přeruší jen skutečná odpověď registru, ne firma, na kterou se neptal.
                    $outages = $recheck->offer($after) ? 0 : $outages;
                } catch (RegisterRejected) {
                    if (++$outages === self::MAX_OUTAGES) {
                        $this->warn('Registr neodpovídá, zbytek firem počká na další běh.');

                        return $failed ? self::FAILURE : self::SUCCESS;
                    }
                } catch (Throwable $error) {
                    report($error);
                    $failed = true;
                }
                Sleep::for(self::PAUSE_MS)->milliseconds();
            }
        } while (count($companies) === $limit);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
