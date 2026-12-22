<?php

namespace App\Domain\Proposals\Commands\SetCompanyDetailsFromRegister\Recheck;

use App\Domain\BusinessRegister\RegisterRejected;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Jednou denně znovu dohledá v registru firmy, které na něj čekají (#209): údaje řečené ručně s IČO, potvrzené
 * nejdéle před `business_register.recheck_days` dny. Firmy najde úzká funkce `register_recheck_companies`, nabídku
 * dělá {@see RegisterRecheck}. Když registr neodpovídá, dávka skončí a zkusí to další den; selhání jedné firmy
 * nahlásí a pokračuje další.
 */
final class RecheckRegisterCommand extends Command
{
    protected $signature = 'companies:recheck-register {--limit=500 : Nejvýš tolik firem v jedné dávce}';

    protected $description = 'Znovu dohledá v registru firmy s ručně řečeným IČO a nabídne převzetí údajů';

    public function handle(RegisterRecheck $recheck): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $since = CarbonImmutable::now()->subDays(max(1, Config::integer('business_register.recheck_days')));
        $failed = false;
        $after = null;

        do {
            /** @var list<object{company_id: string}> $companies */
            $companies = DB::select('select company_id from register_recheck_companies(?, ?, ?)', [$since, $after, $limit]);
            foreach ($companies as $row) {
                $after = $row->company_id;
                try {
                    $recheck->offer($after);
                } catch (RegisterRejected) {
                    $this->warn('Registr neodpovídá, zbytek firem počká na další běh.');

                    return self::SUCCESS;
                } catch (Throwable $error) {
                    report($error);
                    $failed = true;
                }
            }
        } while (count($companies) === $limit);

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
