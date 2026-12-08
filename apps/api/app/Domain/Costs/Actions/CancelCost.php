<?php

namespace App\Domain\Costs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\CostLookup;
use App\Domain\Costs\Events\CostCancelled;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Zruší chybně zapsaný náklad (#1544, story #65 UC-5): stav, ne smazání. Řádek, údaje i doklad (fotka účtenky,
 * uchování dál řídí `ReceiptRetention`) zůstanou; náklad jen vypadne ze součtů, výpisů a kandidátů doložení.
 * Vrátit ho jde akcí {@see RestoreCost}. Už zrušený náklad se nemění (`unchanged`, bez události).
 *
 * Bára ruší sama na výslovný pokyn řemeslníka (zakladatel 25. 11. 2026: „Sama na výslovný pokyn“); jde o vnitřní
 * evidenci firmy, nic nejde ven.
 */
final readonly class CancelCost implements Action, CustomerNever, FreeForUser
{
    public const string CANCELLED = 'cancelled';

    public const string UNCHANGED = 'unchanged';

    public function __construct(public string $costId) {}

    /**
     * @throws Rejection kdo není vlastník firmy
     * @throws ModelNotFoundException cizí nebo neexistující náklad (404)
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        $cost = CostLookup::forCancellation($context->actor, $this->costId);
        // TODO(#1464): náklad přeúčtovaný na vystaveném dokladu odmítnout s důvodem a náklad v řádcích konceptu
        // nechat zrušit až po odebrání z konceptu; vazba nákladu na řádek dokladu (`source_cost_id`) zatím není.
        if ($cost['cancelled']) {
            return ['cost_id' => $this->costId, 'outcome' => self::UNCHANGED];
        }
        DB::table('costs')->where('id', $this->costId)->update(['cancelled_at' => now(), 'updated_at' => now(), 'version' => DB::raw('version + 1')]);
        $context->record(CostCancelled::class, $this->costId, $cost['event']);

        return ['cost_id' => $this->costId, 'outcome' => self::CANCELLED];
    }
}
