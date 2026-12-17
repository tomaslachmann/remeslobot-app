<?php

namespace App\Domain\Documents\Story;

use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use LogicException;

/**
 * Příběh vystaveného dokladu (#1511, story #51: „odesláno, otevřeno, zaplaceno“): kroky ze všech zdrojů
 * ({@see StorySource}) od nejstaršího s časy v pásmu firmy; kroky se stejným časem jdou podle pořadí událostí v logu. Příběh
 * se jen čte z logu událostí a dokladů, nic nezapisuje. Koncept příběh nemá.
 */
final readonly class DocumentStory
{
    /** @param  iterable<StorySource>  $sources */
    public function __construct(private iterable $sources) {}

    /**
     * @return list<StoryStep>
     *
     * @throws LogicException když doklad není vystavený
     */
    public function of(Document $document): array
    {
        if ($document->state !== Document::ISSUED) {
            throw new LogicException('Příběh má jen vystavený doklad.');
        }
        $steps = [];
        foreach ($this->sources as $source) {
            array_push($steps, ...$source->steps($document));
        }

        return StoryStep::ordered($steps, Company::current()->timezone->name);
    }
}
