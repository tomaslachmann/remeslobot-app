<?php

namespace App\Domain\Costs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\CostLookup;
use App\Domain\Costs\Events\CostReceiptAmountCorrected;
use App\Domain\Costs\Events\CostReceiptDetached;
use App\Domain\Documents\Drafts\Sources\BilledCosts;
use App\Domain\Events\EventLog;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Odpojí fotku od nákladu z věty, ke kterému byla doložená omylem (#1461). Náklad zůstane, jen je zase bez
 * dokladu; fotka pak jde zapsat jako samostatná účtenka nebo doložit jinam. Částku, kterou mezitím přepsala
 * oprava podle téže účtenky ({@see CorrectCostFromReceipt}), vrátí na původní: cizí doklad ji měnit neměl a jinak
 * by už opravit nešla. Samostatně zapsanou účtenku (náklad vzniklý z fotky) neodpojuje.
 *
 * Přeúčtovaný náklad (celý nebo položka jeho účtenky, {@see BilledCosts}) odpojit nejde, stejně jako zrušit
 * (`CancelCost`): fotka by se dala zapsat znovu a táž položka přeúčtovat podruhé (review #2162 S3, rozhodnutí
 * orchestrátora 21. 12. 2026). Kontrola drží zámek řádku nákladu jako ostatní změny přeúčtovaného nákladu.
 */
final readonly class DetachCostReceipt implements Action, CustomerNever, FreeForUser
{
    /** TODO(#746): text pro model bez evalu. */
    public const string ON_ISSUED = 'Náklad té fotky je přeúčtovaný na vystavené faktuře, fotku od něj odpojit nejde.';

    /** TODO(#746): text pro model bez evalu. */
    public const string IN_DRAFT = 'Náklad té fotky je přeúčtovaný v konceptu faktury. Nejdřív to z konceptu odeber, pak fotku jde odpojit.';

    public function __construct(public string $fileId) {}

    /** @throws Rejection kdo není vlastník; fotka není doložená; přeúčtovaný náklad ({@see BilledCosts::REJECTION}) */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        // Stejné pořadí zámků jako při doložení a opravě: nejdřív fotka, potom řádek nákladu.
        $costId = CostLookup::lockFile($context, $this->fileId);
        try {
            // I od zrušeného nákladu (#1544): doklad pak jde doložit k platnému nákladu; zrušení se tím nemění.
            $cost = $costId === null ? null : CostLookup::spoken($context->actor, $costId, lock: true, cancelled: true);
        } catch (ModelNotFoundException) {
            $cost = null;
        }
        if ($costId === null || $cost === null || $cost['file_id'] !== $this->fileId) {
            throw new Rejection('not_attached', 'Fotka není doložená k nákladu z věty.');
        }
        BilledCosts::refuse($costId, self::ON_ISSUED, self::IN_DRAFT);
        [$total, $currency] = $this->amountBeforeCorrection($costId, $cost['total'], $cost['currency']);

        DB::table('costs')->where('id', $costId)->update([
            'file_id' => null, 'total' => $total, 'currency' => $currency, 'updated_at' => now(), 'version' => DB::raw('version + 1'),
        ]);
        $context->record(CostReceiptDetached::class, $costId, [
            'file_id' => $this->fileId,
            'previous_total' => $cost['total'], 'previous_currency' => strtolower($cost['currency']),
            'total' => $total, 'currency' => strtolower($currency),
        ]);

        return ['cost_id' => $costId, 'amount_restored' => $total !== $cost['total'] || $currency !== $cost['currency']];
    }

    /**
     * Částka před opravou podle téhle fotky, když náklad pořád nese právě opravenou částku; jinak dnešní částka.
     *
     * @return array{int, string}
     */
    private function amountBeforeCorrection(string $costId, int $total, string $currency): array
    {
        $payload = app(EventLog::class)->latest(CostReceiptAmountCorrected::class, $costId)->payload ?? [];
        $previousTotal = $payload['previous_total'] ?? null;
        $previousCurrency = $payload['previous_currency'] ?? null;
        $corrected = ($payload['file_id'] ?? null) === $this->fileId
            && ($payload['total'] ?? null) === $total && ($payload['currency'] ?? null) === strtolower($currency);

        return $corrected && is_int($previousTotal) && is_string($previousCurrency) ? [$previousTotal, strtoupper($previousCurrency)] : [$total, $currency];
    }
}
