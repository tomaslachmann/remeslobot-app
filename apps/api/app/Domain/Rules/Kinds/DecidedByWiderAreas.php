<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\Book\RuleBook;

/**
 * Druh, jehož dohody o širší oblasti rozhodují i o užší, která do ní patří („nikdy nezahajuj“: zákaz o penězích drží
 * i připomínání nabídek, #56). Až dohoda o užší oblasti skončí, převezme ji i dohoda o širší, takže ji karta ukončení
 * musí říct ({@see RuleBook::after()}). Druh bez téhle schopnosti čte jen dohody oblasti samé (samostatnost).
 */
interface DecidedByWiderAreas extends RuleKind
{
    /**
     * Oblasti, jejichž dohody rozhodují o oblasti `$topic`, od nejužší ({@see MessageAreas::covering()}).
     *
     * @return non-empty-list<string>
     */
    public function decidingAreas(string $topic): array;
}
