<?php

namespace App\Domain\AccessGrants\Kinds;

/**
 * Značka druhu přístupu ({@see AccessKind}), ze kterého server žádná data nedrží, takže po odebrání není co mazat
 * (oznámení, přesměrování). Co se maže, říká modul druhu; parťák po vypnutí dostane jen pravdivý fakt (#1634).
 */
interface HoldsNoData {}
