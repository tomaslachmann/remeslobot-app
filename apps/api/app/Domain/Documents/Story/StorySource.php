<?php

namespace App\Domain\Documents\Story;

use App\Domain\Documents\Document;

/**
 * Zdroj kroků příběhu dokladu (#1511): modul registrovaný pod tagem `DocumentsServiceProvider::STORY_SOURCES`.
 * Nový druh kroku (upomínka, story Platby a upomínky) je nový zdroj a registrace; {@see DocumentStory} se podle druhu
 * nevětví. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
interface StorySource
{
    /** @return list<StoryStep> kroky dokladu `$document` v libovolném pořadí, řadí je {@see DocumentStory} */
    public function steps(Document $document): array;
}
