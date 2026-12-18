<?php

namespace App\Domain\Assistant\StepLog\DirectWrites;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Costs\Cost;
use App\Domain\Steps\StepChange;

/**
 * Společný základ kroků za zápisy nákladu (#1546, story #65): zápis, doložení a odpojení účtenky, upřesnění, oprava,
 * zrušení a obnovení. Výsledek kroku je `change`, `cost_id` a částka nákladu po změně (`total`, `currency`). Částku čte
 * krok z nákladu v okamžiku zápisu kroku (hned po akci), ne z výsledku příkazu; platí tehdy, pozdější oprava ji v kroku
 * nepřepíše. Jen obnovený tah, který spadl mezi akcí a krokem a mezitím byl náklad opraven, zapíše částku novější
 * (nést ji ve výsledku každé akce nákladu by byla změna osmi akcí; nesplněno vědomě). Popis ani zakázku krok nenese (slova řemeslníka a
 * názvy se neukládají podruhé); deník je čte z nákladu (`DrawerStepResource`).
 * Dodavatele ani datum nákupu krok nenese (ADR 0040, jako `cost.recorded`).
 *
 * Modul určuje jen, jaká je to změna ({@see change()}); příkaz, který nic nezměnil, krok nemá.
 */
abstract class CostStep implements DirectWriteStep
{
    /**
     * Změna, kterou příkaz s výsledkem `$data` udělal, nebo `null`, když krok vznikat nemá.
     *
     * @param  array<string, mixed>  $data
     */
    abstract protected function change(array $data): ?StepChange;

    final public function result(Result $result, AssistantTurn $turn): ?array
    {
        $id = $result->data['cost_id'] ?? null;
        $change = $this->change($result->data);
        $cost = $change === null || ! is_string($id) ? null : Cost::query()->find($id, ['id', 'total', 'currency']);
        if ($change === null || $cost === null) {
            return null;
        }

        return ['change' => $change->value, 'cost_id' => $cost->id, 'total' => $cost->total, 'currency' => $cost->currency];
    }
}
