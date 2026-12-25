<?php

namespace App\Domain\Exports\Kinds\AccountantPack\Monthly;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\AccountantPack\AccountantPack;
use App\Domain\Exports\Messages\PackClaim;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * První den měsíce ráno v pásmu firmy spustí balík pro účetní za uplynulý měsíc (#1625), za nejstaršího vlastníka.
 * Skládá se a oznamuje jako každý jiný ({@see StartExport}), ven nic neposílá; běží i v úsporném režimu, model nevolá.
 *
 * Měsíc, jehož balík už platí ({@see self::packed()}) nebo se právě skládá, nechá být, stejně jako měsíc, ve kterém není co balit. Klíč z měsíce
 * drží jedno spuštění na firmu a měsíc: balík, který se ráno nepodařilo složit, další běh nezkouší znovu. Běh po
 * {@see self::TO_HOUR} ani po prvním dni zmeškané balíky nedohání, řemeslník si o ně řekne.
 */
final class MonthlyPackCommand extends Command
{
    private const int FROM_HOUR = 7;

    /** Hodiny navíc jsou pro případ, že plánovač v {@see self::FROM_HOUR} neběžel. */
    private const int TO_HOUR = 12;

    protected $signature = 'exports:monthly-pack {--limit=500 : Nejvýš tolik firem v jedné dávce}';

    protected $description = 'Prvního ráno připraví firmám balík pro účetní za uplynulý měsíc';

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
            $month = Company::current()->today()->firstOfMonth()->previous()->firstOfMonth();
            $owner = Membership::eldestOwner($companyId);

            return $owner === null || self::packed($month) ? null : [$owner, $month];
        });
        if ($due === null) {
            return;
        }
        [$owner, $month] = $due;
        $result = $actions->run(Actor::onBehalfOfTradesman($companyId, $owner), new StartExport(AccountantPack::NAME, $month), "monthly_pack:{$month}");
        if (! $result->ok() && $result->rejectionCode('') !== AccountantPack::EMPTY_MONTH) {
            throw new RuntimeException("Měsíční balík pro účetní se nespustil: {$result->reason}");
        }
    }

    /**
     * Má firma z kontextu za `$month` balík, který platí: účetní už odešel (i neúplný), nebo vznikl až po konci měsíce?
     * Neposlaný z doby před koncem měsíce je jako žádný ({@see PackClaim::outdated()}). Právě skládaný pozná {@see StartExport}.
     */
    private static function packed(LocalDate $month): bool
    {
        return CompanyExport::query()->where('kind', AccountantPack::NAME)->where('month', (string) $month)->where('state', CompanyExport::READY)->get()
            ->contains(fn (CompanyExport $pack): bool => ! PackClaim::outdated($pack) || SharePack::messageWith($pack->id) !== null);
    }
}
