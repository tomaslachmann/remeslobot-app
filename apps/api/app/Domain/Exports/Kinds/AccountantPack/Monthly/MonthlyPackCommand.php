<?php

namespace App\Domain\Exports\Kinds\AccountantPack\Monthly;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\MorningBriefing;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\Exports\MonthlyPack\MonthlyPackActivity;
use App\Domain\Exports\MonthlyPack\MonthlyPackOffer;
use App\Domain\Rules\Activities\Activities;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Od ranní porady prvního pracovního dne měsíce složí balík pro účetní za uplynulý měsíc (#1625, #2442), za nejstaršího
 * vlastníka, má-li firma činnost {@see MonthlyPackActivity} zapnutou (#2538); vypnutá nic nesloží ani neřekne. Hotový
 * nabídne nebo pošle {@see MonthlyPackOffer}. Běží i v úsporném režimu, model nevolá.
 *
 * Měsíc vyhodnotí každé firmě jednou: povedený {@see StartExport} pod klíčem z měsíce ({@see self::KEY}), ať balík spustil,
 * nebo nebylo co, firmu z výběru `monthly_pack_companies` vyřadí. Nezkouší se tak znovu ani balík, který se nepodařilo složit, a doklad
 * přidaný potom nový nevyvolá; řemeslník si o něj řekne. Co se vyhodnotit nestihlo (plánovač neběžel, běh spadl, činnost
 * byla vypnutá), dožene další běh do dne {@see self::LAST_DAY} místního měsíce, potom už nic.
 * Připadne-li první pracovní den později, dohání se 24 hodin od jeho porady: porada 15. v 7:00 → naposledy běh 16. v 6:00.
 */
final class MonthlyPackCommand extends Command
{
    /** Do kterého dne měsíce se zmeškaný balík dožene. */
    private const int LAST_DAY = 14;

    /** Klíč vyhodnocení, za ním první den měsíce balíku. */
    private const string KEY = 'monthly_pack:';

    protected $signature = 'exports:monthly-pack {--limit=500 : Nejvýš tolik firem v jedné dávce}';

    protected $description = 'Od rána prvního pracovního dne měsíce připraví firmám balík pro účetní za uplynulý měsíc';

    public function handle(Actions $actions): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $now = CarbonImmutable::now()->toIso8601ZuluString('microsecond');
        $failed = false;
        $after = null;

        do {
            /** @var list<object{company_id: string}> $companies */
            $companies = DB::select('select company_id from monthly_pack_companies(?, ?, ?, ?)', [$now, self::KEY, $after, $limit]);
            foreach ($companies as $row) {
                $after = $row->company_id;
                try {
                    $this->start($actions, $after);
                } catch (Throwable $error) {
                    report($error);
                    $failed = true;
                }
            }
        } while (count($companies) === $limit);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function start(Actions $actions, string $companyId): void
    {
        /** @var array{string, LocalDate}|null $due */
        $due = CompanyContext::run($companyId, function () use ($companyId): ?array {
            if (! app(Activities::class)->enabled(MonthlyPackActivity::NAME)) {
                return null;
            }
            $today = Company::current()->today();
            $first = $today->firstOfMonth();
            $opens = app(MorningBriefing::class)->firstFrom($first);
            $now = CarbonImmutable::now();
            // První pracovní den může být i později (jen soboty, 1. a 8. května svátek); pak má na spuštění 24 hodin od porady.
            $open = $now >= $opens && ($today->compare($first->plusDays(self::LAST_DAY)) < 0 || $now < $opens->addDay());
            $owner = $open ? Membership::eldestOwner($companyId) : null;

            return $owner === null ? null : [$owner, $first->previous()->firstOfMonth()];
        });
        if ($due === null) {
            return;
        }
        [$owner, $month] = $due;
        $result = $actions->run(Actor::onBehalfOfTradesman($companyId, $owner), new StartExport(AccountantPack::NAME, $month, selfStarted: true), self::KEY.$month);
        if (! $result->ok()) {
            throw new RuntimeException("Měsíční balík pro účetní se nespustil: {$result->reason}");
        }
    }
}
