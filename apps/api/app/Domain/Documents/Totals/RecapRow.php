<?php

namespace App\Domain\Documents\Totals;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\PriceBases\PriceBasis;

/** Jeden řádek rekapitulace DPH (CONTEXT: Rekapitulace DPH): položky téhož režimu a sazby. */
final readonly class RecapRow
{
    private function __construct(
        public string $vatMode,
        public ?string $vatCode,
        public int $vatRateBp,
        public int $base,
        public int $vat,
        public int $total,
    ) {}

    /**
     * @param  int  $amount  součet položek skupiny tak, jak je zadává `$priceBasis`
     *
     * @throws Rejection když je částka mimo rozsah
     */
    public static function of(string $vatMode, ?string $vatCode, int $vatRateBp, int $amount, PriceBasis $priceBasis): self
    {
        $vat = $priceBasis->vat($amount, $vatRateBp);
        $base = $priceBasis->base($amount, $vat);

        return new self($vatMode, $vatCode, $vatRateBp, $base, $vat, ExactAmount::sum([$base, $vat]));
    }

    /** @return array{vat_mode: string, vat_code: string|null, vat_rate_bp: int, base: int, vat: int, total: int} */
    public function toArray(): array
    {
        return [
            'vat_mode' => $this->vatMode,
            'vat_code' => $this->vatCode,
            'vat_rate_bp' => $this->vatRateBp,
            'base' => $this->base,
            'vat' => $this->vat,
            'total' => $this->total,
        ];
    }
}
