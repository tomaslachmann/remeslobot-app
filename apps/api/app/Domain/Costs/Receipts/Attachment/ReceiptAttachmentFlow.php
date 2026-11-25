<?php

namespace App\Domain\Costs\Receipts\Attachment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Costs\Actions\CorrectCostFromReceipt;
use App\Domain\Costs\CostLookup;
use App\Domain\Costs\Receipts\ReceiptReading;
use App\Domain\Costs\Receipts\Receipts;
use App\Support\Tenancy\CompanyContext;
use Closure;
use LogicException;

/**
 * Najde cíl doložení. Jakmile je cíl známý, připojí fotku a předá rozdíl k oznámení.
 *
 * @phpstan-import-type ReceiptOutcome from Receipts
 */
final readonly class ReceiptAttachmentFlow
{
    public function __construct(private Actions $actions) {}

    /** @return ReceiptOutcome|null */
    public function choices(Actor $actor, string $company, PendingReceipt $pending, ReceiptRequest $request, ?string $jobId, ?ReceiptReading $reading): ?array
    {
        $search = $request->mode === ReceiptRequest::FIND;
        if ($request->mode === ReceiptRequest::NEW) {
            return null;
        }
        $listed = $search ? $pending->listedCandidates($jobId) : null;
        if ($listed !== null) {
            return ['status' => Receipts::COST_CHOICE, 'candidates' => $listed];
        }
        $scope = $jobId ?? $reading?->jobId;
        // Při nejisté zakázce může být doklad k dřívějšímu výdaji. Široký seznam slouží jen k upřesnění cíle.
        $unclear = $scope === null && $request->mode === null && in_array('job', $reading->unclear ?? [], true);
        $candidates = CompanyContext::run($company, fn (): array => CostLookup::unfiled(
            $actor, $scope, $reading?->total, $reading?->currency, $request->previousInputId, $search || $unclear,
        ));
        if ($candidates === [] && ! $search && $request->mode !== ReceiptRequest::ATTACH) {
            return null;
        }
        if ($reading !== null) {
            $pending->rememberReading($reading);
        }
        $pending->pauseNew($request);
        $pending->rememberCandidates($request, $scope, $candidates);

        return ['status' => Receipts::COST_CHOICE, 'candidates' => $candidates];
    }

    /**
     * @param  Closure(): ?ReceiptReading  $read
     * @return ReceiptOutcome
     */
    public function attach(
        Actor $actor, string $company, string $fileId, ?string $jobId,
        ReceiptRequest $request, PendingReceipt $pending, Closure $read, ?string $inferredCostId = null,
    ): array {
        if ($request->amountChoice === ReceiptRequest::RECEIPT) {
            return $this->correct($actor, $fileId, $jobId, $request);
        }

        $costId = $request->costId ?? $inferredCostId;
        if ($request->candidateNumber !== null) {
            $costId = $pending->candidate($request, $request->candidateNumber);
        }
        if ($costId === null) {
            return ['status' => Receipts::PENDING_CANDIDATE_REQUIRED];
        }
        $target = CompanyContext::run($company, fn (): array => CostLookup::spoken($actor, $costId));
        $pending->pauseNew($request);

        if ($jobId !== null && $target['job_id'] !== $jobId) {
            return ['status' => Receipts::ATTACHMENT_CONFLICT];
        }
        if ($target['file_id'] === $fileId) {
            return ['status' => Receipts::ATTACHMENT_EXISTS, 'cost_id' => $costId];
        }
        $linked = CompanyContext::run($company, fn (): ?string => CostLookup::ofFile($actor, $fileId));
        if ($linked !== null || $target['file_id'] !== null) {
            return ['status' => Receipts::ATTACHMENT_CONFLICT];
        }

        $reading = $read();
        if ($reading !== null && ! $reading->isReceipt) {
            return ['status' => Receipts::NOT_A_RECEIPT];
        }
        if ($reading?->total === null || $reading->currency === null) {
            return ['status' => Receipts::UNREADABLE];
        }
        $pending->rememberReading($reading);
        $comparison = new ReceiptAttachment($target['total'], $target['currency'], $reading->total, $reading->currency);
        $result = $this->actions->run(
            $actor, $comparison->action($fileId, $costId), InvocationKeys::fromMessage('receipt_attachment', $request->inputId, $fileId),
        );
        if (! $result->ok()) {
            return ['status' => match ($result->data['code'] ?? null) {
                'amount_changed' => Receipts::STALE_CHOICE,
                'attachment_conflict' => Receipts::ATTACHMENT_CONFLICT,
                'unsupported_image' => Receipts::UNSUPPORTED_IMAGE,
                'owner_required' => Receipts::OWNER_REQUIRED,
                default => Receipts::ATTACHMENT_REJECTED,
            }, 'cost_id' => $costId];
        }
        if (($result->data['already_attached'] ?? false) === true) {
            return ['status' => Receipts::ATTACHMENT_EXISTS, 'cost_id' => $costId];
        }

        return ['status' => Receipts::ATTACHED, 'cost_id' => $costId, ...($comparison->differs() ? ['comparison' => $comparison] : [])];
    }

    /** @return ReceiptOutcome */
    private function correct(Actor $actor, string $fileId, ?string $jobId, ReceiptRequest $request): array
    {
        $result = $this->actions->run($actor, new CorrectCostFromReceipt($fileId, $request->inputId, $request->costId, $jobId));
        if (! $result->ok()) {
            return ['status' => ($result->data['code'] ?? null) === 'amount_changed'
                ? Receipts::STALE_CHOICE
                : Receipts::RECEIPT_CORRECTION_UNAVAILABLE];
        }
        $costId = $result->data['cost_id'] ?? null;
        if (! is_string($costId)) {
            throw new LogicException('Chybí ID opraveného nákladu.');
        }

        return [
            'status' => ($result->data['already_corrected'] ?? false) === true ? Receipts::AMOUNT_ALREADY_CORRECTED : Receipts::AMOUNT_CORRECTED,
            'cost_id' => $costId,
        ];
    }
}
