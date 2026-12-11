<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Proposals\Internal\FollowUpCommand;
use App\Domain\Proposals\Internal\ProposalCustomer;
use App\Support\Retry\Backoff;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Zapíše selhaný pokus o navazující krok a odloží další ({@see Backoff}), aby jeden rozbitý
 * návrh nezkoušel plánovač každou minutu ({@see FollowUpCommand}). Návrh bez naplánovaného
 * kroku nechá být.
 */
final readonly class DeferFollowUp implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $proposalId) {}

    /** Zákazník subjektu návrhu: pod stropem neprojde krok nad návrhem jiného zákazníka. */
    public function customerId(): ?string
    {
        return ProposalCustomer::of($this->proposalId);
    }

    public function handle(ActionContext $context): array
    {
        // Na celé sekundy jako ostatní časy návrhu, aby se odklad nezaokrouhlil za další běh.
        $now = now()->toIso8601String();
        $row = DB::selectOne(sprintf(
            'update proposals set follow_up_failures = follow_up_failures + 1, follow_up_at = ?::timestamptz + %s,
                version = version + 1, updated_at = ?::timestamptz
             where id = ? and follow_up_at is not null
             returning follow_up_failures',
            Backoff::intervalSql('(follow_up_failures + 1)'),
        ), [$now, $now, $this->proposalId]);

        return ['proposal_id' => $this->proposalId, 'failures' => $row instanceof stdClass && is_numeric($row->follow_up_failures) ? (int) $row->follow_up_failures : 0];
    }
}
