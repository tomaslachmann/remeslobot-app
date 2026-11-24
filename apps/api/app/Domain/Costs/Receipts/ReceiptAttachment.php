<?php

namespace App\Domain\Costs\Receipts;

use App\Domain\Actions\Actor;
use App\Domain\Costs\Actions\AttachCostReceipt;
use Illuminate\Support\Facades\Cache;

/**
 * Částky, které Bára u rozdílu skutečně nabídla. Krátkodobý podklad pro další tah rozhovoru.
 * Cache je sdílená mezi workery. Při ztrátě podkladu se musí znovu přečíst fotka a položit otázka.
 */
final readonly class ReceiptAttachment
{
    public function __construct(
        public string $inputId,
        public string $turnId,
        public int $total,
        public string $currency,
        public int $receiptTotal,
        public string $receiptCurrency,
    ) {}

    public function remember(Actor $actor, string $fileId, string $costId): void
    {
        Cache::put(self::key($actor, $fileId, $costId), $this, now()->addDay());
    }

    public static function pending(Actor $actor, string $fileId, string $costId): ?self
    {
        $pending = Cache::get(self::key($actor, $fileId, $costId));

        return $pending instanceof self ? $pending : null;
    }

    public function confirmedBy(string $inputId, string $turnId): bool
    {
        return $this->inputId !== $inputId && $this->turnId !== $turnId;
    }

    public function action(string $fileId, string $costId, bool $useReceipt): AttachCostReceipt
    {
        return new AttachCostReceipt($costId, $fileId, $this->receiptTotal, $this->receiptCurrency, $this->total, $this->currency, $useReceipt);
    }

    public static function pauseNew(Actor $actor, string $fileId, string $inputId, string $turnId): void
    {
        Cache::put(self::key($actor, $fileId, 'new'), ['input_id' => $inputId, 'turn_id' => $turnId], now()->addDay());
    }

    public static function allowsNew(Actor $actor, string $fileId, string $inputId, string $turnId, bool $explicit): bool
    {
        $paused = Cache::get(self::key($actor, $fileId, 'new'));

        return ! is_array($paused) || ($explicit && ($paused['input_id'] ?? null) !== $inputId && ($paused['turn_id'] ?? null) !== $turnId);
    }

    private static function key(Actor $actor, string $fileId, string $costId): string
    {
        return "receipt-attachment:{$actor->companyId}:{$actor->id}:{$fileId}:{$costId}";
    }
}
