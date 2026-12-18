<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\ReadReceipt;

use App\Domain\Assistant\StepLog\DirectWrites\CostStep;
use App\Domain\Assistant\Tools\ReadReceipt\ReadReceiptTool;
use App\Domain\Costs\Actions\AttachCostReceipt;
use App\Domain\Costs\Actions\CorrectCostFromReceipt;
use App\Domain\Costs\Actions\DetachCostReceipt;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Steps\StepChange;

/**
 * Účtenka z fotky (`read_receipt`, #504, #1461) jako krok v deníku. Volání provede nejvýš jeden příkaz a krok nese ten:
 * zápis účtenky ({@see RecordCost}) je `cost_recorded`, doložení k nákladu z věty ({@see AttachCostReceipt})
 * `cost_receipt_attached`, odpojení ({@see DetachCostReceipt}) `cost_receipt_detached` a částka podle účtenky
 * ({@see CorrectCostFromReceipt}) `cost_corrected`. Který příkaz to byl, pozná modul podle klíčů jeho výsledku; už
 * doložená fotka a už opravená částka nic nezměnily a krok nemají.
 */
final class ReadReceiptStep extends CostStep
{
    public function name(): string
    {
        return ReadReceiptTool::NAME;
    }

    protected function change(array $data): ?StepChange
    {
        return match (true) {
            array_key_exists('already_attached', $data) => $data['already_attached'] === false ? StepChange::CostReceiptAttached : null,
            array_key_exists('already_corrected', $data) => $data['already_corrected'] === false ? StepChange::CostCorrected : null,
            array_key_exists('amount_restored', $data) => StepChange::CostReceiptDetached,
            array_key_exists('unclear', $data) => StepChange::CostRecorded,
            default => null,
        };
    }
}
