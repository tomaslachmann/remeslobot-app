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
 *
 * Výsledek nenese typ příkazu, proto se pozná podle klíčů ({@see CHANGES}). Každá akce proto MUSÍ svůj klíč vracet
 * (`unclear` zápis, `already_attached` doložení, `amount_restored` odpojení, `already_corrected` oprava částky);
 * přejmenovaný klíč by krok potichu zrušil, což hlídá test `CostStepLogTest` pro každý ze čtyř příkazů.
 */
final class ReadReceiptStep extends CostStep
{
    /** Klíč, který nese jen výsledek daného příkazu, a jeho změna. */
    private const array CHANGES = [
        'already_attached' => StepChange::CostReceiptAttached,
        'already_corrected' => StepChange::CostCorrected,
        'amount_restored' => StepChange::CostReceiptDetached,
        'unclear' => StepChange::CostRecorded,
    ];

    public function name(): string
    {
        return ReadReceiptTool::NAME;
    }

    protected function change(array $data): ?StepChange
    {
        if (($data['already_attached'] ?? false) === true || ($data['already_corrected'] ?? false) === true) {
            return null;
        }
        foreach (self::CHANGES as $key => $change) {
            if (array_key_exists($key, $data)) {
                return $change;
            }
        }

        return null;
    }
}
