<?php

namespace App\Domain\Subscriptions\Arrears;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\Subscriptions\Actions\RestrictUnpaid;
use App\Domain\Subscriptions\Payments\SubscriptionPayments;
use App\Domain\Subscriptions\Subscription;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Každou hodinu projde firmy s neprošlou platbou předplatného (#320): po uplynutí lhůt ({@see Arrears}) firmu
 * převede do úsporného režimu a řekne jí, co platí ({@see ArrearsNotices}); lhůty běží až od upozornění. S vypnutými platbami nedělá nic.
 *
 * Převod má klíč jedněch lhůt, proběhne tedy jednou: když provozovatel firmu z úsporného režimu ručně
 * pustí bez platby, další běh ji tam nevrátí. Selhání jedné firmy nahlásí a pokračuje další.
 */
final class UnpaidSubscriptionsCommand extends Command
{
    protected $signature = 'subscriptions:unpaid {--limit=500 : Nejvýš tolik firem v jedné dávce}';

    protected $description = 'Upozorní firmy s neprošlou platbou předplatného a po lhůtách je převede do úsporného režimu';

    public function handle(Actions $actions, ArrearsNotices $notices, SubscriptionPayments $payments, ReducedModeReasons $reasons): int
    {
        if (! $payments->allows($reasons->get(ArrearsNotices::REASON))) {
            return self::SUCCESS;
        }
        $limit = max(1, (int) $this->option('limit'));
        $now = CarbonImmutable::now()->toIso8601ZuluString('microsecond');
        $failed = false;
        $after = null;

        do {
            /** @var list<object{company_id: string}> $companies */
            $companies = DB::select('select company_id from unpaid_companies(?, ?, ?)', [$now, $after, $limit]);
            foreach ($companies as $row) {
                $after = $row->company_id;
                try {
                    $this->restrict($actions, $after);
                    $notices->remind($after);
                } catch (Throwable $error) {
                    report($error);
                    $failed = true;
                }
            }
        } while (count($companies) === $limit);

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function restrict(Actions $actions, string $companyId): void
    {
        /** @var array{string, string}|null $due */
        $due = CompanyContext::run($companyId, function (): ?array {
            $company = Company::current();
            $subscription = Subscription::query()->sole();
            $arrears = Arrears::of($subscription, $company->timezone);

            return $arrears?->restricted($company->today()) === true ? [$subscription->id, $arrears->key()] : null;
        });
        if ($due === null) {
            return;
        }
        [$subscriptionId, $key] = $due;
        $result = $actions->run(Actor::system($companyId), new RestrictUnpaid($subscriptionId), "subscription_restrict:{$key}");
        if (! $result->ok()) {
            throw new RuntimeException("Firma {$companyId} nepřešla po neprošlé platbě do úsporného režimu: {$result->reason}");
        }
    }
}
