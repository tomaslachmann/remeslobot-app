<?php

namespace App\Domain\Documents\Types;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Support\Registry\Named;
use LogicException;

/**
 * Typ dokladu (CONTEXT: Doklad; ADR 0039): modul v registru {@see DocumentTypes}. Každý typ má vlastní
 * číselnou řadu pod svým jménem, takže faktura a dobropis se číslují nezávisle. Jádro se podle typu
 * nevětví: co typ odlišuje, říká modul.
 */
interface DocumentType extends Named
{
    /**
     * Jméno typu dokladu, který tento typ opravuje (dobropis fakturu), nebo `null`, když typ nic
     * neopravuje. Doklad typu, který něco opravuje, musí odkazovat na vystavený doklad tohoto typu.
     */
    public function corrects(): ?string;

    /**
     * Smí koncept tohoto typu vzniknout přímo na člověka, bez zakázky (ADR 0002, #1885)? Kladně faktura a dobropis. Typ,
     * který něco opravuje ({@see self::corrects()}), zařazení nevolí: jádro ho porovná s opravovaným dokladem
     * (dobropis k faktuře bez zakázky patří témuž člověku, jinak `invalid_original`); jádro se podle typu nevětví.
     */
    public function allowsWithoutJob(): bool;

    /**
     * Sedí částka k úhradě `$payable` k součtu `$total` při způsobu platby `$method`? Pojistka vystavení
     * (`Issuance`): faktura chce přesně součet zaokrouhlený na jednotku způsobu platby, dobropis jako rozdíl dvou
     * zaokrouhlení (`DocumentTotals::correction()`) jen násobek jednotky blíž než o jednotku (review #1411, L2).
     *
     * @throws Rejection když je částka mimo rozsah (`ExactAmount`)
     */
    public function payableFits(int $total, int $payable, PaymentMethod $method): bool;

    /**
     * Titul tištěného dokladu (#1449, design sekce 19). U plátce DPH je doklad daňový a titul to říká; u neplátce
     * je titul jen jméno dokladu a daňový charakter vyvrací poznámka neplátce v tisku.
     */
    public function printedTitle(bool $vatPayer): string;

    /**
     * Doklad tohoto typu ve větě tisku dokladu, který ho opravuje (#1451): „fakturu“ v „Opravuje fakturu č. …“.
     */
    public function printedReference(): string;

    /** Popisek částky k úhradě v tisku dokladu (#1451): „Celkem k úhradě“, u dobropisu „Částka dobropisu“. */
    public function printedAmountLabel(): string;

    /**
     * Nese doklad platební údaje na účet dodavatele: účet a VS v tisku a QR platbu (#1451)? Dobropis ne, peníze
     * vrací dodavatel (rozhodnutí zakladatele v #1451). Platí jen spolu se způsobem platby na účet, složené
     * v `IssuedPayment::paysToSupplierAccount()`.
     */
    public function printsPaymentDetails(): bool;

    /** Kód typu dokladu `DocumentType` v ISDOC 6.0.2 (1 faktura, 2 dobropis…). */
    public function isdocCode(): int;

    /**
     * Číslo dokladu, jak ho čte člověk, PDF (#272) i ISDOC (ADR 0048, rozhodnutí zakladatele 22. 11. 2026
     * v #48: „Faktura = VS, dobropis s D“). `$year` je rok číselné řady, `$number` pořadí v ní.
     *
     * @throws LogicException když se pořadí do čísla nevejde
     */
    public function documentNumber(int $year, int $number): string;

    /**
     * Variabilní symbol dokladu (#271): jen číselná část čísla dokladu, bez předpony typu (ADR 0048).
     *
     * @throws LogicException když se pořadí do čísla nevejde
     */
    public function paymentReference(int $year, int $number): string;
}
