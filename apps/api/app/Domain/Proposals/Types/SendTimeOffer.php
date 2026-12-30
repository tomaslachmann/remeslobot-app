<?php

namespace App\Domain\Proposals\Types;

use Carbon\CarbonImmutable;

/**
 * Kdy zpráva zákazníkovi po souhlasu s kartou odejde (#2550, ADR 0051: „Tlačítko říká čas“). Souhlas to vždy říká sám:
 * `{"decision": "approve", "send_at": "now"}` je výslovné hned, i v noci; `send_at` s okamžikem je odklad na začátek doby
 * zpráv, který stál na tlačítku.
 */
final readonly class SendTimeOffer
{
    /** Pole souhlasu s časem odeslání. */
    public const string ANSWER = 'send_at';

    /** Hodnota {@see self::ANSWER}: hned. */
    public const string NOW = 'now';

    /**
     * @param  CarbonImmutable  $now  kdy se nabídka spočítala
     * @param  CarbonImmutable|null  $opensAt  od kdy zpráva smí odejít podle doby zpráv: `$now`, její nejbližší začátek, nebo `null` = řemeslník ji vypnul
     * @param  bool  $tooLate  na začátku doby zpráv by zpráva už neplatila, odklad proto nejde
     * @param  bool  $night  je noc, kdy je první volbou odklad
     * @param  string|null  $spoken  začátek doby zpráv, jak ho řekne karta („ráno v 8:00“), i když by na něm zpráva už neplatila; `null`, když není na co čekat
     */
    public function __construct(public CarbonImmutable $now, public ?CarbonImmutable $opensAt, public bool $tooLate, public bool $night, public ?string $spoken) {}

    /** Na kdy jde odeslání odložit; `null` = jen hned. */
    public function later(): ?CarbonImmutable
    {
        return $this->opensAt === null || $this->tooLate || $this->opensAt <= $this->now ? null : $this->opensAt;
    }

    /** Odešla by zpráva odložená na `$promised` opravdu v tom čase? Začátek, který mezitím nastal, je hned. */
    public function keeps(CarbonImmutable $promised): bool
    {
        return ! $this->tooLate && $this->opensAt !== null && $this->opensAt->equalTo($promised > $this->now ? $promised : $this->now);
    }
}
