<?php

namespace App\Domain\Company\ReducedMode;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Začátkem dalšího kalendářního měsíce v pásmu firmy vrátí firmu z úsporného režimu kvůli útratě
 * do stavu před ním (rozhodnutí zakladatele 16. 11. 2026, #1118: „Sama se vrátí“). Ostatní důvody
 * se samy nevracejí. Plánovač ho pouští každou hodinu.
 *
 * Firmy najde úzká funkce `reduced_mode_companies`, měsíc firmy se počítá v jejím kontextu a návrat
 * je akce přepínače s okamžikem důvodu: důvod, který se mezitím změnil, akce nechá být. Selhání
 * jedné firmy nahlásí a pokračuje další.
 */
final class ReducedModeReturnCommand extends Command
{
    protected $signature = 'companies:reduced-mode-return {--limit=500 : Nejvýš tolik firem v jedné dávce}';

    protected $description = 'Vrátí firmy z úsporného režimu po tvrdém stropu začátkem dalšího měsíce';

    public function handle(Actions $actions, ReducedModeReasons $reasons): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $names = '{'.implode(',', $reasons->fromSpending()).'}';
        $now = CarbonImmutable::now();
        $failed = false;
        $after = null;

        do {
            /** @var list<object{company_id: string}> $companies */
            $companies = DB::select('select company_id from reduced_mode_companies(?::text[], ?, ?)', [$names, $after, $limit]);
            foreach ($companies as $row) {
                $after = $row->company_id;
                try {
                    $leave = CompanyContext::run($after, fn (): ?SwitchReducedMode => self::due(Company::current(), $now));
                    if ($leave !== null) {
                        $this->returnCompany($actions, $after, $leave);
                    }
                } catch (Throwable $error) {
                    report($error);
                    $failed = true;
                }
            }
        } while (count($companies) === $limit);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** Návrat firmy, jejíž důvod platí z dřívějšího měsíce v jejím pásmu než `$now`; jinak `null`. */
    private static function due(Company $company, CarbonImmutable $now): ?SwitchReducedMode
    {
        if ($company->mode_reason === null || $company->mode_reason_at === null) {
            return null;
        }
        $since = $company->timezone->localDate($company->mode_reason_at);
        $today = $company->timezone->localDate($now);

        return [$since->year, $since->month] < [$today->year, $today->month]
            ? SwitchReducedMode::leave($company->mode_reason, $company->mode_reason_at)
            : null;
    }

    private function returnCompany(Actions $actions, string $companyId, SwitchReducedMode $leave): void
    {
        $key = "reduced-mode-return:{$companyId}:{$leave->reason}:{$leave->reasonSince}";
        $result = $actions->run(Actor::system($companyId), $leave, $key);
        if (! $result->ok()) {
            throw new RuntimeException("Firma {$companyId} se z úsporného režimu nevrátila: {$result->reason}");
        }
    }
}
