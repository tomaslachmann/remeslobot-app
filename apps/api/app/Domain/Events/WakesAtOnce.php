<?php

namespace App\Domain\Events;

/**
 * Typ události, jejíž podnět někdy nesnese odklad (#352, rozhodnutí orchestrátora 22. 11. 2026, D3): stráže, které
 * podnět z kroku tahu zákazníka odkládají (`customer_step`, #1200), ho pustí hned. Srážka dvou zákazníků je
 * taková: o kartě termínu z podržení řemeslník ví, ale o tom, komu čas dát, rozhoduje až návrh z myšlení, a druhé
 * podržení mezitím běží k vypršení. Kdy podnět budí hned, říká typ sám; stráž se podle druhu události nevětví.
 */
interface WakesAtOnce extends Cueing
{
    /** Má podnět z téhle události budit hned, i když ji způsobil krok tahu zákazníka? */
    public function wakesAtOnce(StoredEvent $event): bool;
}
