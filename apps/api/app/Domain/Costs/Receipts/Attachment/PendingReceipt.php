<?php

namespace App\Domain\Costs\Receipts\Attachment;

use App\Domain\Actions\Actor;
use App\Domain\Costs\Receipts\ReceiptReading;
use Illuminate\Support\Facades\Cache;

/**
 * Krátkodobý podklad k fotce, která ještě nemá náklad: přečtené údaje (fotka se platí jednou) a které
 * nedoložené náklady už Bára k fotce viděla. Stav doložení tu není, ten je v databázi. Databázový store
 * povoluje jen data bez tříd.
 *
 * @phpstan-import-type ReceiptSnapshot from ReceiptReading
 */
final readonly class PendingReceipt
{
    private string $key;

    public function __construct(Actor $actor, string $fileId)
    {
        $this->key = "pending-receipt:{$actor->companyId}:{$actor->id}:{$fileId}";
    }

    public function rememberReading(ReceiptReading $reading): void
    {
        Cache::put($this->key.':reading', $reading->snapshot(), now()->addDay());
    }

    public function reading(): ?ReceiptReading
    {
        /** @var ReceiptSnapshot|null $fields */
        $fields = Cache::get($this->key.':reading');

        return $fields === null ? null : ReceiptReading::restore($fields);
    }

    /** @param list<string> $costIds náklady, které výsledek nástroje k fotce vypsal */
    public function rememberOffered(array $costIds): void
    {
        Cache::put($this->key.':offered', array_values(array_unique([...$this->offered(), ...$costIds])), now()->addDay());
    }

    /**
     * Viděla Bára k fotce všechny `$costIds`? Novou účtenku vedle nedoloženého nákladu smí zapsat, jen
     * když o něm ví; náklad, který přibyl později, se jí nejdřív ukáže.
     *
     * @param  list<string>  $costIds
     */
    public function sawAll(array $costIds): bool
    {
        return array_diff($costIds, $this->offered()) === [];
    }

    /** @return list<string> */
    private function offered(): array
    {
        /** @var list<string>|null $offered */
        $offered = Cache::get($this->key.':offered');

        return $offered ?? [];
    }
}
