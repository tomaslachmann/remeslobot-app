<?php

namespace App\Domain\Company\ReducedMode\Reasons\TrialEnd;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\EndPaidTrial;
use App\Domain\Company\ReducedMode\ReducedModeReasons;
use App\Domain\Subscriptions\Arrears\ArrearsNotices;
use App\Domain\Subscriptions\Payments\SubscriptionPayments;
use App\Domain\Subscriptions\Subscription;
use App\Domain\Subscriptions\Trial\Trial;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Každou hodinu převede do úsporného režimu firmy, kterým skončilo zkušební období bez předplatného (#316,
 * {@see Trial::endedWithoutSubscription()}), i když je v něm už drží něco jiného, a Bára to jednou řekne ({@see ArrearsNotices::trialEnded()}). Firmy, které zaplatily,
 * převede mezi platící ({@see EndPaidTrial}, #2496), beze slova. S vypnutými platbami nedělá nic.
 *
 * Převod má klíč jednoho konce zkušebního období, proběhne tedy jednou: když provozovatel firmu z úsporného režimu
 * ručně pustí, další běh ji tam nevrátí. Selhání jedné firmy nahlásí a pokračuje další.
 */
final class EndedTrialsCommand extends Command
{
    protected $signature = 'companies:trial-end {--limit=500 : Nejvýš tolik firem v jedné dávce}';

    protected $description = 'Převede firmy po konci zkušebního období: bez předplatného do úsporného režimu, zaplacené mezi platící';

    public function handle(Actions $actions, ArrearsNotices $notices, SubscriptionPayments $payments, ReducedModeReasons $reasons): int
    {
        if (! $payments->allows($reasons->get(TrialEndReason::NAME))) {
            return self::SUCCESS;
        }
        $now = CarbonImmutable::now();
        $moment = $now->toIso8601ZuluString('microsecond');
        $ended = $this->each(
            'select company_id from ended_trial_companies(?, ?, ?, ?)', [$moment, TrialEndReason::NAME],
            fn (string $companyId) => $this->end($actions, $notices, $companyId, $now),
        );
        $activated = $this->each(
            'select company_id from paid_trial_companies(?, ?, ?)', [$moment],
            fn (string $companyId) => $this->activate($actions, $companyId),
        );

        return $ended && $activated ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Po dávkách projde firmy, které vrátí `$query` s parametry `$bindings`, posledním ID a velikostí dávky.
     *
     * @param  list<string>  $bindings
     * @param  Closure(string): void  $handle
     * @return bool jestli se povedly všechny
     */
    private function each(string $query, array $bindings, Closure $handle): bool
    {
        $limit = max(1, (int) $this->option('limit'));
        $succeeded = true;
        $after = null;

        do {
            /** @var list<object{company_id: string}> $companies */
            $companies = DB::select($query, [...$bindings, $after, $limit]);
            foreach ($companies as $row) {
                $after = $row->company_id;
                try {
                    $handle($after);
                } catch (Throwable $error) {
                    report($error);
                    $succeeded = false;
                }
            }
        } while (count($companies) === $limit);

        return $succeeded;
    }

    /** Bez idempotenčního klíče: spotřeboval by ho i běh, který kvůli právě začatému úspornému režimu nic nezměnil. Opakování zastaví stav firmy. */
    private function activate(Actions $actions, string $companyId): void
    {
        $subscription = CompanyContext::run($companyId, fn (): Subscription => Subscription::query()->sole());
        $result = $actions->run(Actor::system($companyId), new EndPaidTrial($subscription->id));
        if (! $result->ok()) {
            throw new RuntimeException("Zaplacená firma {$companyId} nepřešla po konci zkušebního období mezi platící: {$result->reason}");
        }
    }

    private function end(Actions $actions, ArrearsNotices $notices, string $companyId, CarbonImmutable $now): void
    {
        $subscription = CompanyContext::run($companyId, fn (): Subscription => Subscription::query()->sole());
        // Klíč se spotřebuje i akcí, která nic nezmění, proto se spouští, jen když má co převést.
        if (! Trial::endedWithoutSubscription($subscription, $now)) {
            return;
        }
        $trial = "{$subscription->id}:{$subscription->trial_ends_at?->toIso8601ZuluString()}";
        // Jedna transakce: převedenou firmu už další běh nenajde, věta se proto nesmí ztratit. Bez převodu věta neplatí.
        $result = CompanyContext::run($companyId, function () use ($actions, $notices, $companyId, $subscription, $trial): Result {
            $result = $actions->run(Actor::system($companyId), new EndTrial($subscription->id), "subscription_trial_end:{$trial}");
            $notices->trialEnded($companyId, $trial);

            return $result;
        });
        if (! $result->ok()) {
            throw new RuntimeException("Firma {$companyId} nepřešla po konci zkušebního období do úsporného režimu: {$result->reason}");
        }
    }
}
