<?php

namespace App\Domain\Subscriptions\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\Company;
use App\Domain\Subscriptions\Arrears\Arrears;
use App\Domain\Subscriptions\Arrears\ArrearsNotices;
use App\Domain\Subscriptions\Subscription;

/**
 * Firma po uplynutí lhůt ({@see Arrears}) bez platby přejde do úsporného režimu, jediným přepínačem
 * {@see SwitchReducedMode} (#320). Lhůty ověří znovu pod zámkem předplatného, který bere i přijatá platba
 * ({@see RecordPeriodPayment}): platba zapsaná těsně předtím přechod zastaví, platba těsně po něm firmu vrátí.
 */
final readonly class RestrictUnpaid implements Action, AlwaysConfirm, ConcernsNoCustomer, CustomerNever
{
    public function __construct(public string $subscriptionId) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Do úsporného režimu kvůli nezaplacenému předplatnému převádí jen systém.');
        }
        $subscription = LockedAggregate::find(Subscription::class, $this->subscriptionId);
        $company = Company::current();
        if (Arrears::of($subscription, $company->timezone)?->restricted($company->today()) !== true) {
            return ['switched' => false];
        }

        return ['switched' => SwitchReducedMode::enter(ArrearsNotices::REASON)->handle($context)['switched']];
    }
}
