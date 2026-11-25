<?php

namespace App\Domain\Costs\Receipts\Attachment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\CostLookup;
use App\Domain\Costs\Receipts\ReceiptReading;
use App\Domain\Costs\Receipts\Receipts;
use App\Support\Tenancy\CompanyContext;
use Closure;

/**
 * Najde cíl doložení a předá akci jen ověřené údaje. Při doptání uloží čtení a dvojici nabízených částek.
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
        $candidates = CompanyContext::run($company, fn (): array => CostLookup::unfiled(
            $actor, $search ? $jobId : null, $reading?->total, $reading?->currency, $request->previousInputId, $search,
        ));
        if ($candidates === [] && ! $search) {
            return null;
        }
        if ($reading !== null) {
            $pending->rememberReading($reading);
        }
        $pending->pauseNew($request);
        $pending->rememberCandidates($request, array_column($candidates, 'cost_id'));

        return ['status' => Receipts::COST_CHOICE, 'candidates' => $candidates];
    }

    /**
     * @param  Closure(): ?ReceiptReading  $read
     * @return ReceiptOutcome
     */
    public function attach(
        Actor $actor, string $company, string $fileId, ?string $jobId,
        ReceiptRequest $request, PendingReceipt $pending, Closure $read,
    ): array {
        $comparisons = $pending->comparisons();
        $costId = $request->costId;
        if ($request->amountChoice !== null) {
            $costId ??= count($comparisons) === 1 ? array_key_first($comparisons) : null;
            if ($costId === null || ! isset($comparisons[$costId])) {
                return ['status' => Receipts::PENDING_AMOUNT_REQUIRED];
            }
        }
        if ($request->candidateNumber !== null) {
            $costId = $pending->candidate($request, $request->candidateNumber);
        }
        if ($costId === null) {
            return ['status' => Receipts::PENDING_CANDIDATE_REQUIRED];
        }
        $target = CompanyContext::run($company, fn (): array => CostLookup::spoken($actor, $costId));
        $pending->pauseNew($request);

        if ($target['file_id'] === $fileId) {
            return ['status' => Receipts::ATTACHMENT_EXISTS, 'cost_id' => $costId];
        }
        $linked = CompanyContext::run($company, fn (): ?string => CostLookup::ofFile($actor, $fileId));
        if ($linked !== null || $target['file_id'] !== null || ($jobId !== null && $target['job_id'] !== $jobId)) {
            return ['status' => Receipts::ATTACHMENT_CONFLICT];
        }
        $comparison = $comparisons[$costId] ?? null;
        if ($comparison !== null) {
            if ($comparison->total === $target['total'] && $comparison->currency === $target['currency']) {
                if ($request->amountChoice !== null && $request->follows($comparison->inputId, $comparison->turnId)) {
                    return $this->apply($actor, $comparison->action($fileId, $costId, $request->amountChoice === ReceiptRequest::RECEIPT));
                }

                return ['status' => Receipts::AMOUNT_CHOICE, 'cost_id' => $costId, 'comparison' => $comparison];
            }
            if ($request->amountChoice !== null) {
                return ['status' => Receipts::STALE_CHOICE, 'cost_id' => $costId];
            }
        }

        $reading = $read();
        if ($reading !== null && ! $reading->isReceipt) {
            return ['status' => Receipts::NOT_A_RECEIPT];
        }
        if ($reading?->total === null || $reading->currency === null) {
            return ['status' => Receipts::UNREADABLE];
        }
        if ($reading->total === $target['total'] && $reading->currency === $target['currency']) {
            return $this->apply($actor, new AttachCostReceipt($costId, $fileId, $reading->total, $reading->currency));
        }

        $comparison = new ReceiptAttachment($request->inputId, $request->turnId, $target['total'], $target['currency'], $reading->total, $reading->currency);
        $pending->rememberReading($reading);
        $pending->rememberComparison($costId, $comparison);

        return ['status' => Receipts::AMOUNT_CHOICE, 'cost_id' => $costId, 'comparison' => $comparison];
    }

    /** @return ReceiptOutcome */
    private function apply(Actor $actor, AttachCostReceipt $attachment): array
    {
        $result = $this->actions->run($actor, $attachment);
        if (! $result->ok()) {
            if (($result->data['code'] ?? null) === 'amount_changed') {
                return ['status' => Receipts::STALE_CHOICE, 'cost_id' => $attachment->costId];
            }

            return ['status' => match ($result->data['code'] ?? null) {
                'attachment_conflict' => Receipts::ATTACHMENT_CONFLICT,
                'unsupported_image' => Receipts::UNSUPPORTED_IMAGE,
                'owner_required' => Receipts::OWNER_REQUIRED,
                default => Receipts::ATTACHMENT_REJECTED,
            }];
        }

        return [
            'status' => ($result->data['already_attached'] ?? false) === true ? Receipts::ATTACHMENT_EXISTS : Receipts::ATTACHED,
            'cost_id' => $attachment->costId,
        ];
    }
}
