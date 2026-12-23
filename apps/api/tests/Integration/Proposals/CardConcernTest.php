<?php

use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Proposals\Allowances\CardConcern;
use Illuminate\Support\Str;

/*
 * Oblast karty (#488, {@see CardConcern::ofActions()}): „příště se neptat“ i řady schválení platí pro jednu oblast.
 *
 * | situace | výsledek |
 * |---|---|
 * | všechny akce karty v jedné oblasti | karta má tu oblast |
 * | akce ve dvou oblastech, v obou pořadích | karta oblast nemá, takže povolení jen jedné z nich nenabídne |
 */

it('karta s úkony ve dvou oblastech oblast nemá, ať povolení jedné nepustí i druhou', function () {
    $appointment = new CancelForTradesman((string) Str::uuid7(), 1);
    $invoice = IssueDocument::ofCard([
        'document_id' => (string) Str::uuid7(), 'expected_version' => 1, 'payable' => 100_00, 'preview_digest' => null,
        'payment_method' => 'cashless', 'due_days' => 14, 'bank_account_id' => null, 'preview' => ['buyer' => []],
    ]);

    expect(CardConcern::ofActions([$appointment])?->area)->toBe('appointments')
        ->and(CardConcern::ofActions([$invoice])?->area)->toBe('money')
        ->and(CardConcern::ofActions([$appointment, $invoice]))->toBeNull()
        ->and(CardConcern::ofActions([$invoice, $appointment]))->toBeNull();
});
