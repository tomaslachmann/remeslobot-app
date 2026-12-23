<?php

namespace App\Domain\Subscriptions\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\Company;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Domain\Subscriptions\Arrears\ArrearsNotices;
use App\Domain\Subscriptions\Events\ArrearsNotified;
use App\Domain\Subscriptions\Subscription;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * První upozornění na nezaplacené předplatné spustí lhůty ({@see Arrears}, #320): dokud neodešlo, úsporný režim
 * nemůže začít. Volá ho {@see ArrearsNotices} v transakci, která upozornění zapíše. Podruhé nic nezmění, stejně jako
 * bez neprošlé platby nebo když má firma ještě zaplaceno.
 */
final readonly class RecordArrearsNotice implements Action, AlwaysConfirm, ConcernsNoCustomer, CustomerNever
{
    public function __construct(public string $subscriptionId) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Lhůty nezaplaceného předplatného spouští jen systém.');
        }
        $subscription = LockedAggregate::find(Subscription::class, $this->subscriptionId);
        $now = CarbonImmutable::now();
        if ($subscription->arrears_notified_at !== null || $subscription->unpaid_since?->lessThanOrEqualTo($now) !== true) {
            return ['notified' => false, 'version' => $subscription->version];
        }

        AggregateVersion::advance($subscription, $subscription->version);
        $subscription->update(['arrears_notified_at' => $now]);
        $arrears = Arrears::of($subscription, Company::current()->timezone) ?? throw new LogicException('Upozornění bez lhůt.');
        $context->record(ArrearsNotified::class, $subscription->id, [
            'due_on' => (string) $arrears->dueOn,
            'restricted_from' => (string) $arrears->restrictedFrom,
            'version' => $subscription->version,
        ]);

        return ['notified' => true, 'version' => $subscription->version];
    }
}
