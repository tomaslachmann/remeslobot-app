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
use App\Domain\Documents\Drafts\Sources\BilledCosts;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Zruší chybně zapsaný náklad (#1544, story #65 UC-5): stav, ne smazání. Řádek, údaje i doklad (fotka účtenky,
 * uchování dál řídí `ReceiptRetention`) zůstanou; náklad jen vypadne ze součtů, výpisů a kandidátů doložení.
 * Vrátit ho jde akcí {@see RestoreCost}. Už zrušený náklad se nemění (`unchanged`, bez události).
 *
 * Bára ruší sama na výslovný pokyn řemeslníka (zakladatel 25. 11. 2026: „Sama na výslovný pokyn“); jde o vnitřní
 * evidenci firmy, nic nejde ven. Přeúčtovaný náklad (v konceptu nebo na vystaveném dokladu, #1464) se nezruší.
 */
final readonly class CancelCost implements Action, CustomerNever, FreeForUser
{
    public const string CANCELLED = 'cancelled';

    public const string UNCHANGED = 'unchanged';

    /** Kód odmítnutí: náklad je přeúčtovaný v konceptu nebo na vystaveném dokladu (#1464). */
    public const string BILLED = BilledCosts::REJECTION;

    private const string ON_ISSUED = 'Náklad je přeúčtovaný na vystavené faktuře, zrušit ho nejde.';

    private const string IN_DRAFT = 'Náklad je přeúčtovaný v konceptu faktury. Nejdřív ho z konceptu odeber, pak ho jde zrušit.';

    public function __construct(public string $costId) {}

    /**
     * @throws Rejection kdo není vlastník firmy; přeúčtovaný náklad ({@see self::BILLED})
     * @throws ModelNotFoundException cizí nebo neexistující náklad (404)
     */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        $cost = CostLookup::forCancellation($context->actor, $this->costId);
        if ($cost['cancelled']) {
            return ['cost_id' => $this->costId, 'outcome' => self::UNCHANGED];
        }
        // Přeúčtovaný náklad (#1464) se nezruší; zámek nákladu drží i úprava konceptu, která zdroj zapisuje.
        BilledCosts::refuse($this->costId, self::ON_ISSUED, self::IN_DRAFT);
        DB::table('costs')->where('id', $this->costId)->update(['cancelled_at' => now(), 'updated_at' => now(), 'version' => DB::raw('version + 1')]);
        $context->record(CostCancelled::class, $this->costId, $cost['event']);

        return ['cost_id' => $this->costId, 'outcome' => self::CANCELLED];
    }
}
