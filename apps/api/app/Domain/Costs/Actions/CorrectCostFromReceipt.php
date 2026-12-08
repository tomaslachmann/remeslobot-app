<?php

namespace App\Domain\Costs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\CompanyRoles;
use App\Domain\Costs\CostLookup;
use App\Domain\Costs\Events\CostReceiptAmountCorrected;
use App\Domain\Costs\Events\CostReceiptAttached;
use App\Domain\Events\EventLog;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** Samostatný pokyn po doložení. Částka pochází z události téže fotky, nikoli od modelu. */
final readonly class CorrectCostFromReceipt implements Action, CustomerNever, FreeForUser
{
    public function __construct(
        public string $fileId,
        public string $inputId,
        public ?string $costId = null,
        public ?string $jobId = null,
    ) {}

    /** @throws Rejection|ModelNotFoundException */
    public function handle(ActionContext $context): array
    {
        CompanyRoles::requireOwner($context);
        $costId = CostLookup::lockFile($context, $this->fileId);
        if ($costId === null || ($this->costId !== null && $this->costId !== $costId)) {
            throw new Rejection('receipt_correction_unavailable', 'Fotka není doložená k tomuto nákladu.');
        }
        $cost = CostLookup::spoken($context->actor, $costId, lock: true);
        $attached = app(EventLog::class)->latest(CostReceiptAttached::class, $costId);
        if ($attached === null || ($attached->payload['file_id'] ?? null) !== $this->fileId || $cost['file_id'] !== $this->fileId
            || ($this->jobId !== null && $this->jobId !== $cost['job_id'])) {
            throw new Rejection('receipt_correction_unavailable', 'Fotka není doložená k tomuto nákladu.');
        }
        if (InvocationKeys::of($attached->causationId) === AttachCostReceipt::key($this->inputId, $this->fileId, $costId)) {
            throw new Rejection('instruction_required', 'Změnu částky potvrď samostatným pokynem po doložení.');
        }
        $payload = $attached->payload;
        $total = $payload['receipt_total'] ?? null;
        $currency = $payload['receipt_currency'] ?? null;
        if (! is_int($total) || ! is_string($currency)) {
            throw new Rejection('receipt_correction_unavailable', 'Ve záznamu chybí částka účtenky.');
        }
        $currency = strtoupper($currency);
        if ($cost['total'] === $total && $cost['currency'] === $currency) {
            return ['cost_id' => $costId, 'already_corrected' => true];
        }
        if ($cost['total'] !== ($payload['total'] ?? null) || strtolower($cost['currency']) !== ($payload['currency'] ?? null)) {
            throw new Rejection('amount_changed', 'Náklad se od doložení změnil.');
        }

        RecordCost::assertValues(null, null, $currency, $total, null, null);
        DB::table('costs')->where('id', $costId)->update(['total' => $total, 'currency' => $currency, 'updated_at' => now(), 'version' => DB::raw('version + 1')]);
        $context->record(CostReceiptAmountCorrected::class, $costId, [
            'file_id' => $this->fileId,
            'previous_total' => $cost['total'], 'previous_currency' => strtolower($cost['currency']),
            'total' => $total, 'currency' => strtolower($currency),
        ]);

        return ['cost_id' => $costId, 'already_corrected' => false, 'previous_total' => $cost['total'], 'previous_currency' => $cost['currency']];
    }
}
