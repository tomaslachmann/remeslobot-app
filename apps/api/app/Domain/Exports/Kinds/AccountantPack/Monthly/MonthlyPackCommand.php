<?php

namespace App\Domain\Exports\Kinds\AccountantPack\Monthly;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\MorningBriefing;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\CompanyExport;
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
 * První pracovní den měsíce v čase ranní porady složí balík pro účetní za uplynulý měsíc (#1625, #2442), za nejstaršího
 * vlastníka, má-li firma činnost {@see MonthlyPackActivity} zapnutou (#2538); vypnutá nic nesloží ani neřekne. Hotový
 * nabídne nebo pošle {@see MonthlyPackOffer}. Běží i v úsporném režimu, model nevolá.
 *
 * Měsíc, jehož balík už platí ({@see self::packed()}) nebo se právě skládá, nechá být, stejně jako měsíc, ve kterém není co balit. Klíč z měsíce
 * drží jedno spuštění na firmu a měsíc: balík, který se ráno nepodařilo složit, další běh nezkouší znovu. Běh po
 * {@see self::TO_HOUR} ani po tom dni zmeškané balíky nedohání, řemeslník si o ně řekne.
 */
final class MonthlyPackCommand extends Command
{
    /** Dřív Bára sama nic nedělá, ani když je ranní porada domluvená na noc. */
    private const int FROM_HOUR = 6;

    /** Hodiny navíc jsou pro pozdější poradu a pro případ, že plánovač ráno neběžel. */
    private const int TO_HOUR = 20;

    protected $signature = 'exports:monthly-pack {--limit=500 : Nejvýš tolik firem v jedné dávce}';

    protected $description = 'První pracovní den měsíce ráno připraví firmám balík pro účetní za uplynulý měsíc';

    public function handle(Actions $actions): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $now = CarbonImmutable::now()->toIso8601ZuluString('microsecond');
        $failed = false;
        $after = null;

        do {
            /** @var list<object{company_id: string}> $companies */
            $companies = DB::select('select company_id from month_opening_companies(?, ?, ?, ?, ?)', [$now, self::FROM_HOUR, self::TO_HOUR, $after, $limit]);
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
            if (! app(Activities::class)->enabled(MonthlyPackActivity::NAME) || ! self::morning()) {
                return null;
            }
            $month = Company::current()->today()->firstOfMonth()->previous()->firstOfMonth();
            $owner = Membership::eldestOwner($companyId);

            return $owner === null || self::packed($month) ? null : [$owner, $month];
        });
        if ($due === null) {
            return;
        }
        [$owner, $month] = $due;
        $result = $actions->run(Actor::onBehalfOfTradesman($companyId, $owner), new StartExport(AccountantPack::NAME, $month, selfStarted: true), "monthly_pack:{$month}");
        if (! $result->ok() && $result->rejectionCode('') !== AccountantPack::EMPTY_MONTH) {
            throw new RuntimeException("Měsíční balík pro účetní se nespustil: {$result->reason}");
        }
    }

    /** Je ve firmě z kontextu první pracovní den měsíce a už začala ranní porada? */
    private static function morning(): bool
    {
        $company = Company::current();
        $today = $company->today();
        $briefing = app(MorningBriefing::class)->firstFrom($today->firstOfMonth());

        return $company->timezone->localDate($briefing)->compare($today) === 0 && CarbonImmutable::now() >= $briefing;
    }

    /**
     * Má firma z kontextu za `$month` hotový balík, místo kterého se nemá sestavit nový ({@see SharePack::outdated()})?
     * Právě skládaný pozná {@see StartExport}.
     */
    private static function packed(LocalDate $month): bool
    {
        return CompanyExport::query()->where('kind', AccountantPack::NAME)->where('month', (string) $month)->where('state', CompanyExport::READY)->get()
            ->contains(fn (CompanyExport $pack): bool => ! SharePack::outdated($pack));
    }
}
