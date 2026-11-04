<?php

namespace App\Domain\Rooms\Outbound;

/**
 * Nabídka kanálů místnosti pro řemeslníka, který píše sám (#180): kanály, kterými jde zprávu
 * teď doručit, a výchozí z nich (`null`, když výchozí kanál doručit nejde). Skládá ji jen
 * {@see CustomerOutbox::offer()}.
 */
final readonly class ChannelOffer
{
    /**
     * @param  list<string>  $channels
     */
    public function __construct(
        public array $channels,
        public ?string $replyChannel,
    ) {}
}
