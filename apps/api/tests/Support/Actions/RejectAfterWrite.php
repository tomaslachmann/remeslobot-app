<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Membership;

/**
 * Neutrální testovací akce: zapíše členství a pak příkaz odmítne. Data odmítnutí obsahují
 * i `code`, který kód důvodu přepsat nesmí.
 */
final readonly class RejectAfterWrite implements Action, Free
{
    public function __construct(
        public string $userId,
        public int $detail = 7,
    ) {}

    public function handle(ActionContext $context): array
    {
        Membership::query()->create(['user_id' => $this->userId, 'role' => 'member']);

        throw new Rejection('test_rejected', 'Odmítnuto testem.', ['detail' => $this->detail, 'code' => 'overwritten']);
    }
}
