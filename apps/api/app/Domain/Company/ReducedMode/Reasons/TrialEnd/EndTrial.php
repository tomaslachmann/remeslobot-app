<?php

namespace App\Domain\Company\ReducedMode\Reasons\TrialEnd;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Subscriptions\Actions\RecordPeriodPayment;
use App\Domain\Subscriptions\Subscription;
use App\Domain\Subscriptions\Trial\Trial;
use Carbon\CarbonImmutable;

/**
 * Firma po konci zkušebního období bez předplatného přejde do úsporného režimu, jediným přepínačem
 * {@see SwitchReducedMode} (#316). Konec ověří znovu pod zámkem předplatného, který bere i přijatá platba
 * ({@see RecordPeriodPayment}): platba zapsaná těsně předtím přechod zastaví, platba těsně po něm firmu vrátí.
 */
final readonly class EndTrial implements Action, AlwaysConfirm, ConcernsNoCustomer, CustomerNever
{
    public function __construct(public string $subscriptionId) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Do úsporného režimu po konci zkušebního období převádí jen systém.');
        }
        $subscription = LockedAggregate::find(Subscription::class, $this->subscriptionId);
        if (! Trial::endedWithoutSubscription($subscription, CarbonImmutable::now())) {
            return ['switched' => false];
        }

        return ['switched' => SwitchReducedMode::enter(TrialEndReason::NAME)->handle($context)['switched']];
    }
}
