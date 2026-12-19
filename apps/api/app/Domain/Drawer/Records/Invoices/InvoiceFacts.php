<?php

namespace App\Domain\Drawer\Records\Invoices;

use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Drawer\Records\Documents\DocumentDateKind;

/** Co Bára o faktuře ví: číslo, odběratel ze snímku, částka k úhradě, kolik zbývá a stav úhrady (#52 část B2). */
final readonly class InvoiceFacts
{
    public function __construct(
        public string $number,
        public ?string $buyer,
        public int $payable,
        public int $outstanding,
        public string $currency,
        public BillingState $state,
    ) {}

    /** „Jan Novák, 2 375 Kč, zbývá 1 375 Kč, splatnost 2026-12-07“; u uhrazené bez zbytku. */
    public function summary(?string $dueDate): string
    {
        return self::joined([$this->undated(), $dueDate === null ? null : 'splatnost '.$dueDate]);
    }

    /** „Jan Novák, 2 375 Kč, zbývá 1 375 Kč“: věta bez data, které aplikace říká sama ({@see forApp()}). */
    public function undated(): string
    {
        return self::joined([$this->buyer, SpokenAmount::of($this->payable, $this->currency), $this->outstanding > 0 ? 'zbývá '.SpokenAmount::of($this->outstanding, $this->currency) : null]);
    }

    /**
     * Řádek pro aplikaci: věta bez data a datum zvlášť, aby seznam i detail ukazovaly den jedním formátem a aplikace
     * žádný text neparsovala (#2066).
     *
     * @return array{summary: string, date: array{kind: value-of<DocumentDateKind>, day: string}|null}
     */
    public function forApp(?string $dueDate): array
    {
        return ['summary' => $this->undated(), 'date' => $dueDate === null ? null : ['kind' => DocumentDateKind::Due->value, 'day' => $dueDate]];
    }

    /** @param  list<string|null>  $parts */
    private static function joined(array $parts): string
    {
        return implode(', ', array_filter($parts, fn (?string $part) => $part !== null && $part !== ''));
    }
}
