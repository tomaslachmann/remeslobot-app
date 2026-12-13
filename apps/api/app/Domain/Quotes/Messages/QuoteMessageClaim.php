<?php

namespace App\Domain\Quotes\Messages;

use App\Domain\Documents\Totals\TaxNote;
use App\Domain\Documents\Totals\VatNote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Tvrzení šablony zprávy s odkazem na nabídku (#1530, CONTEXT: Tvrzení): poslední den platnosti odeslané verze, kterou
 * zákazník v portálu uvidí, okamžik, kdy platnost skončí (půlnoc po posledním dni v pásmu firmy), a částka k úhradě
 * s větou o dani ({@see VatNote}, #1994). Skládá ho kód ze snímku verze, nikdy z textu modelu.
 */
final readonly class QuoteMessageClaim implements TemplateClaim
{
    /**
     * @param  CarbonImmutable|null  $validUntil  poslední den platnosti (půlnoc UTC); `null` = verze platnost nemá
     * @param  CarbonImmutable|null  $expiresAt  konec posledního dne platnosti v pásmu firmy; `null` = platí stále
     * @param  int|null  $payable  částka k úhradě v haléřích (CZK); `null` = verze pravdivou větu o částce nemá, zpráva ji pak neříká
     * @param  VatNote|null  $tax  věta o dani k částce; `null` právě když chybí částka
     */
    private function __construct(public ?CarbonImmutable $validUntil, public ?CarbonImmutable $expiresAt, public ?int $payable, public ?VatNote $tax) {}

    /** Poslední den platnosti `$until` verze nabídky v pásmu firmy `$timezone` s částkou `$payable` a větou o dani `$tax` (obojí, nebo ani jedno). */
    public static function of(?LocalDate $until, Timezone $timezone, ?int $payable = null, ?VatNote $tax = null): self
    {
        $amount = $payable !== null && $tax !== null;

        return new self(
            $until === null ? null : CarbonImmutable::parse((string) $until, 'UTC'),
            $until === null ? null : $timezone->days($until, $until)->end,
            $amount ? $payable : null,
            $amount ? $tax : null,
        );
    }

    /** Tvrzení z verze `$revision`: platnost, částka v korunách a věta o dani ze snímku verze (částka jen s pravdivou větou o dani). */
    public static function ofRevision(QuoteRevision $revision, Timezone $timezone): self
    {
        $payable = $revision->totals['payable'] ?? null;

        return self::of($revision->validUntil(), $timezone, is_int($payable) ? $payable : null, TaxNote::kind($revision->totals));
    }
}
