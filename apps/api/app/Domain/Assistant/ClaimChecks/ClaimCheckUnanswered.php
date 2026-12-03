<?php

namespace App\Domain\Assistant\ClaimChecks;

use UnexpectedValueException;

/**
 * Kontrola tvrzení ({@see ClaimCheck}) neodpověděla podle schématu (useknutá, odmítnutá odpověď). Selhání kontroly je
 * zavřené: text neodejde, tah spadne a job ho zopakuje (#1713 to drží v seznamu výjimek, které jádro tahu modelu nevrací).
 */
final class ClaimCheckUnanswered extends UnexpectedValueException {}
