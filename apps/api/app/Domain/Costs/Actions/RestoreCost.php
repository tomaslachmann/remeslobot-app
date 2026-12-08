<?php

namespace App\Domain\Costs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\CostLookup;
use App\Domain\Costs\Events\CostRestored;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Obnoví náklad zrušený akcí {@see CancelCost} (#1544, „vrať ho“): náklad se vrátí do součtů a výpisů i s dokladem,
 * který měl (fotka u zrušeného nákladu zůstává). Nezrušený náklad se nemění (`unchanged`, bez události).
 */
final readonly class RestoreCost implements Action, CustomerNever, FreeForUser
{
    public const string RESTORED = 'restored';

    public function __construct(public string $costId) {}

    /**
     * @throws Rejection kdo není vlastník firmy
     * @throws ModelNotFoundException cizí nebo neexistující náklad (404)
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        $cost = CostLookup::forCancellation($context->actor, $this->costId);
        if (! $cost['cancelled']) {
            return ['cost_id' => $this->costId, 'outcome' => CancelCost::UNCHANGED];
        }
        DB::table('costs')->where('id', $this->costId)->update(['cancelled_at' => null, 'updated_at' => now(), 'version' => DB::raw('version + 1')]);
        $context->record(CostRestored::class, $this->costId, $cost['event']);

        return ['cost_id' => $this->costId, 'outcome' => self::RESTORED];
    }
}
