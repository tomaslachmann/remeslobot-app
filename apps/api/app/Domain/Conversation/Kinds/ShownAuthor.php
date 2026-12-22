<?php

namespace App\Domain\Conversation\Kinds;

/**
 * Druh záznamu, který se modelu ukazuje pod jiným autorem, než kdo ho píše ({@see EntryKind::author()}). Autor druhu
 * říká, kdo smí záznam zapsat a čí slova to jsou (spouštění tahů, opora tvrzení), a to se tím nemění. Záznam, který
 * zapsal systém o něčem, co Bára neudělala, by ale modelu pod `assistant` říkal „tohle je moje“: úkon řemeslníka
 * v aplikaci si tak připsala (živá zkouška #2174). Vlastnost druhu, jádro se podle jména druhu nevětví
 * ({@see EntryKinds::shownAuthor()}).
 */
interface ShownAuthor extends EntryKind
{
    /** Hodnota `author` záznamu v datech pro model. */
    public function shownAuthor(): string;
}
