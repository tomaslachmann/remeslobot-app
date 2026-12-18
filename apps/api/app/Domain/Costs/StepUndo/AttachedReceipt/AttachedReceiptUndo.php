<?php

namespace App\Domain\Costs\StepUndo\AttachedReceipt;

use App\Domain\Actions\Action;
use App\Domain\Costs\Actions\DetachCostReceipt;
use App\Domain\Costs\Cost;
use App\Domain\Costs\Events\CostReceiptAttached;
use App\Domain\Costs\StepUndo\CostStepUndo;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepChange;
use LogicException;

/**
 * Vrácení doložení účtenky k nákladu z věty (`cost_receipt_attached`) z deníku: fotka se odpojí akcí
 * {@see DetachCostReceipt} (náklad zůstane bez dokladu a částka přepsaná podle téže fotky se vrátí). Krok fotku nenese;
 * která to byla, říká událost `cost.receipt_attached` příkazu, který krok zapsal (`action_invocation_id`). Vrátit jde,
 * dokud je u nákladu pořád ta fotka: odpojenou nebo mezitím nahrazenou jinou vrátit nejde.
 */
final class AttachedReceiptUndo extends CostStepUndo
{
    public const string NOT_ATTACHED = 'Účtenka z tohohle kroku už u nákladu není, není co vracet.';

    public function __construct(private readonly EventLog $events) {}

    public function name(): string
    {
        return StepChange::CostReceiptAttached->value;
    }

    protected function refusalFor(Cost $cost, AssistantStep $step): ?string
    {
        $file = $this->file($step);

        return $file !== null && $cost->file_id === $file ? null : self::NOT_ATTACHED;
    }

    public function action(AssistantStep $step): Action
    {
        return new DetachCostReceipt($this->file($step) ?? throw new LogicException('Krok doložení bez události doložení.'));
    }

    /** Fotka, kterou příkaz kroku doložil; `null`, když událost doložení k příkazu není. */
    private function file(AssistantStep $step): ?string
    {
        $attached = array_values(array_filter(
            $this->events->matching(CostReceiptAttached::class, aggregateId: $this->costId($step)),
            fn (StoredEvent $event): bool => $event->causationId === $step->action_invocation_id,
        ));
        $file = $attached === [] ? null : $attached[0]->payload['file_id'] ?? null;

        return is_string($file) ? $file : null;
    }
}
