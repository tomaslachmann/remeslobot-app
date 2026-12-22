<?php

namespace App\Domain\Costs\Receipts\Attachment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\Actions\CorrectCostFromReceipt;
use App\Domain\Costs\Actions\DetachCostReceipt;
use App\Domain\Costs\CostLookup;
use App\Domain\Costs\Events\CostReceiptAttached;
use App\Domain\Costs\Events\CostReceiptDetached;
use App\Domain\Costs\Receipts\ReceiptReading;
use App\Domain\Costs\Receipts\Receipts;
use App\Domain\Documents\Drafts\Sources\BilledCosts;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

/**
 * Fotka a náklad z věty (#1461): komu může volná fotka patřit, doložení, oprava částky podle účtenky a odpojení.
 * Každý krok vychází ze stavu v databázi a z událostí nákladu, ne z toho, co si Bára pamatuje z minulého tahu.
 *
 * @phpstan-import-type ReceiptOutcome from Receipts
 * @phpstan-import-type ReceiptCandidate from Receipts
 */
final readonly class ReceiptAttachmentFlow
{
    /** Kolik odpojení téže fotky od nabízených nákladů log vrátí; víc jich mezi nejvýš osmi náklady nebývá. */
    private const int DETACHMENTS_LIMIT = 200;

    public function __construct(private Actions $actions, private EventLog $events) {}

    /**
     * Nedoložené náklady z věty, ke kterým může volná fotka patřit. Náklad, od kterého řemeslník tuhle fotku
     * někdy nechal odpojit, je mezi nimi označený (`detached`): sám se k němu už nepřipojí, na výslovný pokyn ano.
     *
     * @return list<ReceiptCandidate>
     */
    public function candidates(Actor $actor, string $company, string $fileId, ?string $jobId, ReceiptReading $reading, ReceiptRequest $request): array
    {
        $scope = $jobId ?? $reading->jobId;
        // Při nejisté zakázce může být doklad k dřívějšímu výdaji kdekoli; široký seznam slouží jen k upřesnění cíle.
        $wide = $scope === null && in_array('job', $reading->unclear, true);

        return CompanyContext::run($company, function () use ($actor, $fileId, $scope, $reading, $request, $wide): array {
            $candidates = CostLookup::unfiled($actor, $scope, $reading->total, $reading->currency, $request->previousInputId, $wide);
            $detached = $this->detachedFrom($fileId, array_column($candidates, 'cost_id'));

            return array_map(fn (array $candidate): array => [...$candidate, 'detached' => in_array($candidate['cost_id'], $detached, true)], $candidates);
        });
    }

    /**
     * Které z nákladů `$costIds` už fotku `$fileId` někdy měly a řemeslník ji od nich nechal odpojit. Poslední
     * odpojení každého nákladu je vidět hned; starší (mezitím od něj odpojili i jinou fotku) dá log, jakmile se usadí.
     *
     * @param  list<string>  $costIds
     * @return list<string>
     */
    private function detachedFrom(string $fileId, array $costIds): array
    {
        $latest = array_keys(array_filter(
            $this->events->latestOf(CostReceiptDetached::class, $costIds),
            fn (StoredEvent $event): bool => ($event->payload['file_id'] ?? null) === $fileId,
        ));
        $earlier = $this->events->settledAfter(CostReceiptDetached::class, fn (): array => $costIds, ['file_id' => $fileId], '0:0', self::DETACHMENTS_LIMIT);

        return array_values(array_unique([...$latest, ...array_column($earlier, 'aggregate_id')]));
    }

    /**
     * Náklad, ke kterému se volná fotka doloží bez dalšího ptaní, nebo `null`. Buď má jediný kandidát stejnou
     * částku i měnu jako účtenka, nebo Bára předala, že řemeslník fotkou dokládá dřívější náklad, kandidát je
     * jediný a už ho k fotce viděla vedle účtenky. Naslepo se náklad s jinou částkou nepřipojí: v živém běhu
     * Bára doložení předala i u účtenky za jinou věc (#1461, scéna E). Shoda částky fotku nikdy nevrátí k nákladu,
     * od kterého ji řemeslník nechal odpojit, ani při předaném doložení: omyl ze shody by se jen zopakoval, když
     * řemeslník řekl jiný náklad. Vrátí ji tam `cost_id`, nebo když je to jediný nedoložený náklad.
     *
     * @param  list<ReceiptCandidate>  $candidates
     */
    public function target(array $candidates, ReceiptReading $reading, ReceiptRequest $request, PendingReceipt $pending): ?string
    {
        if ($request->mode === ReceiptRequest::NEW) {
            return null;
        }
        $same = array_values(array_filter(
            $candidates,
            fn (array $candidate): bool => $candidate['total'] === $reading->total && $candidate['currency'] === $reading->currency && ! $candidate['detached'],
        ));
        if (count($same) === 1) {
            return $same[0]['cost_id'];
        }
        $ids = array_column($candidates, 'cost_id');

        return $request->attaches() && count($ids) === 1 && $pending->sawAll($ids) ? $ids[0] : null;
    }

    /**
     * Doloží volnou fotku k nákladu `$costId`; zapsaná částka zůstane a rozdíl jde ve výsledku k oznámení.
     *
     * @param  Closure(): ?ReceiptReading  $read
     * @return ReceiptOutcome
     *
     * @throws ModelNotFoundException cizí nebo neexistující náklad
     */
    public function attach(Actor $actor, string $company, string $fileId, ?string $jobId, ReceiptRequest $request, string $costId, Closure $read): array
    {
        $target = CompanyContext::run($company, fn (): array => CostLookup::spoken($actor, $costId));
        if (($jobId !== null && $target['job_id'] !== $jobId) || $target['file_id'] !== null) {
            return ['status' => Receipts::ATTACHMENT_CONFLICT];
        }

        $reading = $read();
        if ($reading !== null && ! $reading->isReceipt) {
            return ['status' => Receipts::NOT_A_RECEIPT];
        }
        if ($reading?->total === null || $reading->currency === null) {
            return ['status' => Receipts::UNREADABLE];
        }
        $comparison = new ReceiptAttachment($target['total'], $target['currency'], $reading->total, $reading->currency);
        $result = $this->actions->run($actor, $comparison->action($fileId, $costId), AttachCostReceipt::key($request->inputId, $fileId, $costId));
        if (! $result->ok()) {
            return ['status' => match ($result->data['code'] ?? null) {
                'amount_changed' => Receipts::STALE_CHOICE,
                'attachment_conflict' => Receipts::ATTACHMENT_CONFLICT,
                'unsupported_image' => Receipts::UNSUPPORTED_IMAGE,
                'owner_required' => Receipts::OWNER_REQUIRED,
                default => Receipts::ATTACHMENT_REJECTED,
            }];
        }
        // Přehraný výsledek téže zprávy by po odpojení tvrdil vazbu, která už není.
        if ($result->replayed && CompanyContext::run($company, fn (): ?string => CostLookup::attachedTo($actor, $fileId)) !== $costId) {
            return ['status' => Receipts::ATTACHMENT_REJECTED];
        }

        return ['status' => Receipts::ATTACHED, 'cost_id' => $costId, ...($comparison->differs() ? ['comparison' => $comparison] : []), ...Receipts::invocation($result)];
    }

    /**
     * Stav fotky doložené k nákladu `$costId`: náklad a rozdíl proti účtence, jak ho nese událost doložení.
     *
     * @return ReceiptOutcome
     */
    public function attached(Actor $actor, string $company, string $fileId, string $costId, string $status = Receipts::ATTACHMENT_EXISTS): array
    {
        return CompanyContext::run($company, function () use ($actor, $fileId, $costId, $status): array {
            $cost = CostLookup::spoken($actor, $costId);
            $payload = $this->events->latest(CostReceiptAttached::class, $costId)->payload ?? [];
            $total = $payload['receipt_total'] ?? null;
            $currency = $payload['receipt_currency'] ?? null;
            $comparison = ($payload['file_id'] ?? null) === $fileId && is_int($total) && is_string($currency)
                ? new ReceiptAttachment($cost['total'], $cost['currency'], $total, strtoupper($currency))
                : null;

            return ['status' => $status, 'cost_id' => $costId, ...($comparison?->differs() === true ? ['comparison' => $comparison] : [])];
        });
    }

    /**
     * Na výslovný pokyn přepíše částku nákladu částkou z jeho doložené účtenky; částku bere akce z události.
     *
     * @return ReceiptOutcome
     */
    public function correct(Actor $actor, string $company, string $fileId, string $costId, ?string $jobId, ReceiptRequest $request): array
    {
        $result = $this->actions->run($actor, new CorrectCostFromReceipt($fileId, $request->inputId, $request->costId, $jobId));
        if (! $result->ok()) {
            return $this->attached($actor, $company, $fileId, $costId, match ($result->data['code'] ?? null) {
                'amount_changed' => Receipts::STALE_CHOICE,
                'instruction_required' => Receipts::INSTRUCTION_REQUIRED,
                default => Receipts::RECEIPT_CORRECTION_UNAVAILABLE,
            });
        }
        if (($result->data['cost_id'] ?? null) !== $costId) {
            throw new LogicException('Oprava vrátila jiný náklad, než ke kterému je fotka doložená.');
        }
        $previous = $result->data['previous_total'] ?? null;
        $currency = $result->data['previous_currency'] ?? null;

        return [
            'status' => ($result->data['already_corrected'] ?? false) === true ? Receipts::AMOUNT_ALREADY_CORRECTED : Receipts::AMOUNT_CORRECTED,
            'cost_id' => $costId,
            ...(is_int($previous) && is_string($currency) ? ['previous' => ['total' => $previous, 'currency' => $currency]] : []),
            ...Receipts::invocation($result),
        ];
    }

    /**
     * Odpojí fotku od nákladu z věty, ke kterému byla doložená omylem. Výsledek nese i ostatní nedoložené náklady,
     * ke kterým fotka může patřit: Bára tak má `cost_id`, kterým v témže tahu provede „patří k materiálu“. Náklady
     * z výsledku viděla, takže novou účtenku smí zapsat hned a fotku na pokyn vrátit. Bez uloženého čtení fotky
     * (po dni) ostatní náklady nezná: výsledek je pak nenese vůbec (`candidates` chybí, není prázdné) a dá je další
     * volání s `file_id`.
     *
     * @return ReceiptOutcome
     */
    public function detach(Actor $actor, string $company, string $fileId, string $costId, ?string $jobId, ReceiptRequest $request, PendingReceipt $pending): array
    {
        $result = $this->actions->run($actor, new DetachCostReceipt($fileId));
        if (! $result->ok()) {
            // Přeúčtovaný náklad (#1465) Bára řekne pravdivě, ne jako fotku bez nákladu.
            return ['status' => $result->rejectionCode('') === BilledCosts::REJECTION ? BilledCosts::REJECTION : Receipts::NOT_ATTACHED, 'cost_id' => $costId];
        }
        $reading = $pending->reading();
        $others = $reading === null ? null : array_values(array_filter(
            $this->candidates($actor, $company, $fileId, $jobId, $reading, $request),
            fn (array $candidate): bool => $candidate['cost_id'] !== $costId,
        ));
        $pending->rememberOffered([$costId, ...array_column($others ?? [], 'cost_id')]);

        return [
            'status' => Receipts::DETACHED, 'cost_id' => $costId, ...($others === null ? [] : ['candidates' => $others]),
            'amount_restored' => ($result->data['amount_restored'] ?? false) === true, ...Receipts::invocation($result),
        ];
    }
}
