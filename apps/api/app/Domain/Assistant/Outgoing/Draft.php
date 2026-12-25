<?php

namespace App\Domain\Assistant\Outgoing;

use App\Domain\Units\Money\StatesMoney;

/**
 * Návrh odchozího textu, který prošel formálním kontraktem cesty ({@see OutgoingText}).
 */
final readonly class Draft
{
    /**
     * @param  string  $text  hotový text, jak ho člověk dostane
     * @param  string  $written  text, jak ho napsal model (u zákazníka se zástupnými místy `{claim:n}`)
     * @param  list<array<string, mixed>>  $claims  tvrzení v interním tvaru
     * @param  array<string, mixed>  $basis  co cesta pro kanál připravila k podkladům kontroly
     * @param  bool  $aboveGate  text slibuje víc, než pustila brána: je to nález bez kontroly
     * @param  bool  $money  text mluví o penězích ({@see StatesMoney}): nález kontroly platí, i když ho opakování nepotvrdí
     */
    public function __construct(
        public string $text,
        public string $written,
        public array $claims = [],
        public array $basis = [],
        public bool $aboveGate = false,
        public bool $money = false,
    ) {}
}
