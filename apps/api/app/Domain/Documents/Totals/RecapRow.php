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

    /**
     * Rozdíl dvou řádků téže skupiny (`$this` minus `$before`): o kolik oprava změnila základ, DPH a celkem.
     *
     * @throws Rejection když je částka mimo rozsah
     */
    public function less(self $before): self
    {
        return new self($this->vatMode, $this->vatCode, $this->vatRateBp, ExactAmount::subtract($this->base, $before->base), ExactAmount::subtract($this->vat, $before->vat), ExactAmount::subtract($this->total, $before->total));
    }

    /**
     * Řádek s DPH (a tím i celkem) jinou o `$vat` haléřů při stejném základu.
     *
     * @throws Rejection když je částka mimo rozsah
     */
    public function withVatShifted(int $vat): self
    {
        return new self($this->vatMode, $this->vatCode, $this->vatRateBp, $this->base, ExactAmount::sum([$this->vat, $vat]), ExactAmount::sum([$this->total, $vat]));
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
