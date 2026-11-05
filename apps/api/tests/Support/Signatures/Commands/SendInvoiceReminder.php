<?php

namespace Tests\Support\Signatures\Commands;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use Tests\Support\Risk\RiskActions;

/** Upomínka k vystavené faktuře: nemění částku, podpis nepotřebuje. */
final readonly class SendInvoiceReminder implements Action, ConcernsNoCustomer, ConfirmUntilGranted
{
    public function handle(ActionContext $context): array
    {
        RiskActions::$executed[] = self::class;

        return ['done' => self::class, 'signature' => $context->signature];
    }
}
