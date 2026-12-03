<?php

namespace App\Domain\Assistant\Handoff\DoneWrites\RecordPayment;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Handoff\DoneWrites\WriteSummary;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Documents\Totals\SpokenAmount;
use Illuminate\Support\Facades\DB;

/** Zapsaná platba (`record_payment`) na kartě předání: částka a číslo dokladu, ke kterému patří; bez věty by řemeslník platbu zapsal podruhé. */
final readonly class RecordPaymentSummary implements WriteSummary
{
    public function name(): string
    {
        return RecordPaymentTool::NAME;
    }

    public function sentence(Result $result, AssistantTurn $turn): ?string
    {
        $id = $result->data['payment_id'] ?? null;
        $row = is_string($id) ? DB::table('payment_allocations')->join('documents', 'documents.id', '=', 'payment_allocations.document_id')
            ->where('payment_allocations.payment_id', $id)->first(['payment_allocations.amount', 'documents.number']) : null;
        if ($row === null) {
            return null;
        }
        $number = $row->number === null ? '' : ' k dokladu č. '.(is_scalar($row->number) ? (string) $row->number : '');

        return 'Platba '.SpokenAmount::of(is_numeric($row->amount) ? (int) $row->amount : 0).' je zapsaná'.$number.'.';
    }
}
