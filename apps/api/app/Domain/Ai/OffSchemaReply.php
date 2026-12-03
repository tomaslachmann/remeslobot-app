<?php

namespace App\Domain\Ai;

use UnexpectedValueException;

/**
 * Volání modelu stranou (kontrola tvrzení, výběr kandidáta…) neodpovědělo podle schématu: odpověď se useknula, nebo ji
 * model odmítl. Selhání je zavřené: výsledek se nepoužije a tah, který volání spustil, spadne a job ho zopakuje (#1713
 * ji drží v seznamu výjimek, které jádro tahu modelu nevrací). Na rozdíl od {@see ModelFailed} volání proběhlo.
 */
final class OffSchemaReply extends UnexpectedValueException {}
