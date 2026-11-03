<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Company\Events\MemberAccepted;
use App\Domain\Company\Membership;
use App\Domain\Company\MembershipState;
use App\Support\Tenancy\UserContext;
use LogicException;

/** Přijetí pozvání je firemní akce, kterou smí provést jen pozvaný. */
final readonly class AcceptMembership implements Action, AlwaysConfirm, ConcernsNoCustomer
{
    public function __construct(public string $membershipId) {}

    public function handle(ActionContext $context): array
    {
        $userId = UserContext::active();
        if ($context->actor->kind !== ActorKind::Tradesman || strtolower($context->actor->id ?? '') !== $userId) {
            throw new LogicException('Pozvání smí přijmout jen pozvaný uživatel.');
        }
        $membership = Membership::query()->findOrFail($this->membershipId);
        if (strtolower($membership->user_id) !== $userId) {
            throw new LogicException('Pozvání patří jinému uživateli.');
        }
        $updated = Membership::query()->whereKey($membership->id)
            ->where('state', MembershipState::Pending->value)
            ->update(['state' => MembershipState::Active->value]);
        if ($updated === 1) {
            $context->record(MemberAccepted::class, $membership->id, ['user_id' => $userId]);
        }

        return ['membership_id' => $membership->id];
    }
}
