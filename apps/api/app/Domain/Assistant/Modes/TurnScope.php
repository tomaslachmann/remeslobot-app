<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Assistant\Tools\TurnTool;

/**
 * Rozsah zákazníka, ve kterém brána o voláních tahu rozhoduje (#344, review #348 S2). V rozhovoru
 * se zákazníkem ho dává režim (zákazník místnosti, i „žádný“ u místnosti bez člověka), ne nástroj:
 * nástroj, který podle argumentu modelu načte termín jiného zákazníka, rozsah nerozšíří, volání
 * brána odmítne. Kde zákazník tahu není (rozhovor s řemeslníkem), určí rozsah nástroj
 * ({@see TurnTool::person()}). Rozsah pak nese strop verdiktu ({@see VerdictCeiling}).
 */
final readonly class TurnScope
{
    private function __construct(
        /** Rozsah daný režimem? */
        private bool $fixed,
        /** Zákazník rozsahu daného režimem (`null` = žádný). */
        private ?string $personId,
    ) {}

    /** Rozhovor se zákazníkem `$personId` (`null` = místnost bez člověka). */
    public static function customer(?string $personId): self
    {
        return new self(true, $personId === null ? null : strtolower($personId));
    }

    /** Tah bez zákazníka (rozhovor s řemeslníkem): rozsah určí nástroj z cílového agregátu. */
    public static function byTool(): self
    {
        return new self(false, null);
    }

    /** Pustí rozsah volání, které se podle nástroje týká zákazníka `$claimed`? */
    public function admits(?string $claimed): bool
    {
        return ! $this->fixed || $claimed === null || strtolower($claimed) === $this->personId;
    }

    /** Zákazník, v jehož rozsahu brána rozhodne volání, o kterém nástroj tvrdí `$claimed`. */
    public function person(?string $claimed): ?string
    {
        return $this->fixed ? $this->personId : $claimed;
    }
}
