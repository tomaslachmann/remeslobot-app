<?php

namespace App\Domain\Documents\Issuance;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Support\Time\LocalDate;

/**
 * Platební podmínky dokladu (#271, rozhodnutí zakladatele 22. 11. 2026): způsob platby a lhůta splatnosti ve dnech
 * od dne vystavení. Splatnost (CONTEXT: Splatnost) je den vystavení plus lhůta a zapečetí se do dokladu se
 * způsobem platby; hotovost QR platbu nedostane.
 *
 * Lhůta je vstup vystavení s výchozími 14 dny. Mez lhůty hlídá i CHECK `documents_due_date_check`.
 * TODO(#48): Bára lhůtu navrhne podle starých faktur zákazníka nebo podle diktátu; dnes přijde jen vstupem akce.
 */
final readonly class PaymentTerms
{
    /** Výchozí lhůta splatnosti ve dnech (zakladatel 22. 11. 2026). */
    public const int DEFAULT_DUE_DAYS = 14;

    /** Nejdelší lhůta splatnosti ve dnech; stejnou mez hlídá CHECK `documents_due_date_check`. */
    public const int MAX_DUE_DAYS = 365;

    /**
     * @param  int  $dueDays  lhůta splatnosti ve dnech od dne vystavení; 0 = splatné v den vystavení
     *
     * @throws Rejection `invalid_due_term`, když je lhůta záporná nebo delší než {@see self::MAX_DUE_DAYS}
     */
    public function __construct(public PaymentMethod $method, public int $dueDays = self::DEFAULT_DUE_DAYS)
    {
        if ($dueDays < 0 || $dueDays > self::MAX_DUE_DAYS) {
            throw new Rejection('invalid_due_term', 'Lhůta splatnosti musí být 0 až 365 dní.', ['due_days' => $dueDays]);
        }
    }

    /** Den splatnosti: den vystavení plus lhůta v kalendářních dnech (počítá se v UTC, kde má každý den 24 hodin). */
    public function dueDate(LocalDate $issueDate): LocalDate
    {
        return LocalDate::fromString(gmdate('Y-m-d', $issueDate->utcMidnight() + $this->dueDays * 86400));
    }

    /**
     * Podmínky v otisku náhledu ({@see DocumentContent::digest()}).
     *
     * @return array{payment_method: string, due_days: int}
     */
    public function toArray(): array
    {
        return ['payment_method' => $this->method->value, 'due_days' => $this->dueDays];
    }
}
