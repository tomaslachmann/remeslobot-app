<?php

namespace App\Domain\AccessGrants\Kinds;

/**
 * Značka druhu přístupu ({@see AccessKind}), ze kterého server drží data a po odebrání je smaže (kalendář, kontakty).
 * Druh bez značky nic nemaže, takže parťák po vypnutí smazání dostane jen u ní, nikdy omylem u nového druhu (#1634).
 */
interface ForgetsData {}
