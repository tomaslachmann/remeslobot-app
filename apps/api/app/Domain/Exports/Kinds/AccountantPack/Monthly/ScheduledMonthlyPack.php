<?php

namespace App\Domain\Exports\Kinds\AccountantPack\Monthly;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Assistant\MorningBriefing;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\AnnounceExport;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\Exports\MonthlyPack\MonthlyPackActivity;
use App\Domain\Exports\MonthlyPack\MonthlyPackOffer;
use App\Domain\Rules\Activities\Activities;
use App\Domain\Scheduling\Activities\PlannedRun;
use App\Domain\Scheduling\Activities\ScheduledActivity;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Od ranní porady prvního pracovního dne měsíce složí balík pro účetní za uplynulý měsíc (#1625, #2442), za nejstaršího
 * vlastníka, má-li firma činnost {@see MonthlyPackActivity} zapnutou (#2538); vypnutá nic nesloží ani neřekne. Hotový
 * nabídne nebo pošle {@see MonthlyPackOffer}. Běží i v úsporném režimu, model nevolá.
 *
 * Měsíc vyhodnotí každé firmě jednou: vyřízený je, když pod klíčem z měsíce ({@see self::KEY}) prošel {@see StartExport},
 * nebo ho odmítl, protože není co balit. Nezkouší se tak znovu ani balík, který se nepodařilo složit, a doklad přidaný
 * potom nový nevyvolá; řemeslník si o něj řekne. Co se vyhodnotit nestihlo (výpadek, činnost byla vypnutá), se dožene
 * do dne {@see self::CATCH_UP_UNTIL} místního měsíce, a je-li první pracovní den později, ještě celý ten den. Dohání se
 * jen mimo noc ({@see MorningBriefing::opensAt()}); hotový balík na ni počká stejně ({@see AnnounceExport}).
 */
final readonly class ScheduledMonthlyPack implements ScheduledActivity
{
    /** Do kterého dne měsíce se zmeškaný balík dožene. */
    private const int CATCH_UP_UNTIL = 14;

    /** Klíč vyhodnocení, za ním první den měsíce balíku. */
    private const string KEY = 'monthly_pack:';

    public function __construct(private Activities $activities, private MorningBriefing $mornings, private Actions $actions) {}

    public function name(): string
    {
        return MonthlyPackActivity::NAME;
    }

    /** Období je měsíc balíku, jeho první den. */
    public function next(CarbonImmutable $now, ?LocalDate $since): ?PlannedRun
    {
        if (! $this->activities->enabled(MonthlyPackActivity::NAME)) {
            return null;
        }
        $timezone = Company::current()->timezone;
        $thisMonth = $timezone->localDate($now)->firstOfMonth();
        $lastMonth = $thisMonth->previous()->firstOfMonth();
        $opens = $this->mornings->firstFrom($thisMonth);
        $at = $opens->max($this->mornings->opensAt($now));
        $day = $timezone->localDate($at);
        $open = $day->compare($thisMonth->plusDays(self::CATCH_UP_UNTIL - 1)) <= 0 || $day->compare($timezone->localDate($opens)) <= 0;

        return $open && ! InvocationKeys::settled(self::KEY.$lastMonth, AccountantPack::EMPTY_MONTH)
            ? new PlannedRun($lastMonth, $at)
            : new PlannedRun($thisMonth, $this->mornings->firstFrom(AccountantPack::next($thisMonth)));
    }

    public function run(PlannedRun $run): bool
    {
        $companyId = CompanyContext::active();
        $owner = Membership::eldestOwner($companyId);
        if ($owner === null) {
            return false;
        }
        $result = $this->actions->run(Actor::onBehalfOfTradesman($companyId, $owner), new StartExport(AccountantPack::NAME, $run->for, selfStarted: true), self::KEY.$run->for);
        if (! $result->ok() && ($result->data['code'] ?? null) !== AccountantPack::EMPTY_MONTH) {
            throw new RuntimeException("Měsíční balík pro účetní se nespustil: {$result->reason}");
        }

        return true;
    }
}
