<?php

namespace App\Domain\Drawer\Records;

/**
 * Značka druhu záznamu, který čte jen vlastník firmy (zakladatel 9. 11. 2026: „Finance jen majitel“). Komu
 * druh nepatří, tomu registr ({@see RecordKinds::refusal()}) čtení odmítne s důvodem, ne tichou prázdnou
 * stránkou: z prázdna by Bára usoudila, že záznam není. {@see RecordKind::excluded()} druhu zůstává pojistkou.
 */
interface OwnerOnly {}
