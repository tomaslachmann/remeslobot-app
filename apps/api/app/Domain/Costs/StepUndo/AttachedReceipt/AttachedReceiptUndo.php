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

    /**
     * Fotku, kterou krok doložil, říká poslední událost doložení nákladu, a to jen když je pořád u nákladu: události
     * všech nákladů stránky se čtou jedním dotazem. Dřívější doložení téhož nákladu vrátit nejde, novější je přebilo.
     */
    protected function refusalsFor(array $steps, array $costs): array
    {
        $attached = $this->events->latestOf(CostReceiptAttached::class, array_values(array_map(fn (Cost $cost) => $cost->id, array_filter($costs, fn (Cost $cost) => $cost->file_id !== null))));
        $refusals = [];
        foreach ($steps as $step) {
            $event = $attached[$this->costId($step) ?? ''] ?? null;
            $refusals[$step->id] = $event !== null && $event->causationId === $step->action_invocation_id && ($event->payload['file_id'] ?? null) === $costs[$this->costId($step) ?? '']->file_id ? null : self::NOT_ATTACHED;
        }

        return $refusals;
    }

    protected function refusalFor(Cost $cost, AssistantStep $step): ?string
    {
        return $this->refusalsFor([$step], [$cost->id => $cost])[$step->id];
    }

    public function action(AssistantStep $step): ?Action
    {
        $file = $this->file($step);

        return $file === null ? null : new DetachCostReceipt($file);
    }

    /** Fotka, kterou příkaz kroku doložil; `null`, když krok nenese náklad nebo událost doložení k příkazu není. */
    private function file(AssistantStep $step): ?string
    {
        $cost = $this->costId($step);
        $attached = $cost === null ? [] : array_values(array_filter(
            $this->events->matching(CostReceiptAttached::class, aggregateId: $cost),
            fn (StoredEvent $event): bool => $event->causationId === $step->action_invocation_id,
        ));
        $file = $attached === [] ? null : $attached[0]->payload['file_id'] ?? null;

        return is_string($file) ? $file : null;
    }
}
