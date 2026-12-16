<?php

namespace App\Domain\CustomerPortal\Sharing;

use App\Domain\CustomerPortal\CustomerPortalServiceProvider;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;

/**
 * Druh záznamu, ke kterému si řemeslník vyžádá odkaz do portálu a pošle ho zákazníkovi sám (#2047; zakladatel
 * 15. 12. 2026: „Tlačítko Sdílet v mobilu (Doporučeno)“). Modul pod {@see CustomerPortalServiceProvider::SHARED_RECORDS};
 * {@see SharedPortalLinks} se zeptá každého druhu, podle druhu se nevětví. ID jsou UUID, takže záznam najde nejvýš
 * jeden druh.
 */
interface SharedRecord
{
    /**
     * Komu a k čemu odkaz patří, stejně jako u zprávy, která se zákazníkovi s tímto záznamem posílá
     * ({@see PortalMessageRecipient}), nebo `null`: záznam tohoto druhu ve firmě z kontextu volajícího není, nebo ho
     * stránka portálu neukazuje (koncept, neodeslaná nabídka, nepodepsaný protokol).
     */
    public function recipient(string $id): ?PortalMessageRecipient;
}
