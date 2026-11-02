<?php

use App\Support\Database\TransactionLock;
use Illuminate\Support\Facades\DB;

it('zámek do konce transakce mimo transakci odmítne: hned by skončil a nic neřadil', function () {
    expect(fn () => TransactionLock::acquire('test', 'klic'))->toThrow(LogicException::class, 'jen v transakci')
        ->and(DB::transaction(fn () => TransactionLock::acquire('test', 'klic')))->toBeNull();
});
