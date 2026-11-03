<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Company\Events\MemberAdded;
use App\Domain\Company\Membership;

final readonly class AddMember implements Action, AlwaysConfirm, ConcernsNoCustomer
{
    public function __construct(
        public string $userId,
        public string $role,
    ) {}

    public function handle(ActionContext $context): array
    {
        $membership = Membership::query()->create([
            'user_id' => $this->userId,
            'role' => $this->role,
        ]);
        $context->record(MemberAdded::class, $membership->id, ['user_id' => $this->userId, 'role' => $membership->role->value]);

        return ['membership_id' => $membership->id];
    }
}
