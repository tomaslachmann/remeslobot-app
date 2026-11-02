<?php

namespace App\Domain\Rooms\Channels\Share;

use App\Domain\Rooms\Channels\Channel;

/**
 * Sdílení do parťáka (#85): obsah sdílí řemeslník do místnosti, kterou zvolí; odesílatele identifikátorem neoznačuje.
 */
final class ShareChannel implements Channel
{
    public function name(): string
    {
        return 'share';
    }

    public function senderIdentifierType(): ?string
    {
        return null;
    }
}
