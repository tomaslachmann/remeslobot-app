<?php

namespace App\Domain\Assistant\Tools\CheckedText;

use App\Domain\Assistant\ClaimChecks\Kinds\CheckKind;

/**
 * Co o textu po kontrole ({@see CheckedText}) říká volající nástroj, ne jádro (#1281): místnost, kam text jde,
 * druh kontrolního volání, pokusy nástroje a jestli text odejde hned. Rozhovor píše do místnosti subjektu tahu,
 * myšlení do místnosti zákazníka ze složky subjektu.
 */
final readonly class CheckedTextScope
{
    /**
     * @param  string  $checkKind  jméno druhu kontroly ({@see CheckKind})
     * @param  bool  $sends  text odejde hned a nesmí slibovat víc, než pustila brána; jinak jde na kartu
     */
    public function __construct(
        public string $roomId,
        public string $checkKind,
        public TextAttempts $attempts,
        public bool $sends,
    ) {}
}
