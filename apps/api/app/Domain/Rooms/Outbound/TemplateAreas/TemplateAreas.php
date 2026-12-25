<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Support\Registry\NamedRegistry;

/**
 * Registr oblastí zpráv ({@see TemplateArea}, pod {@see RoomsServiceProvider::TEMPLATE_AREAS}). Z něj berou oblasti
 * dohoda „nikdy nezahajuj“ ({@see MessageAreas}) i nástroj, kterým Bára u vlastního textu oblast označí (#260).
 * Klíčem je jméno oblasti ({@see TemplateArea::name()}); každá šablona zařazení říká výslovně (#1613), jádro šablon
 * na modul oblasti neodkazuje.
 *
 * @extends NamedRegistry<TemplateArea>
 */
final class TemplateAreas extends NamedRegistry implements MessageAreas
{
    public function about(string $name): ?string
    {
        return $this->find($name)?->about();
    }

    public function autonomyAbout(string $name): ?string
    {
        $area = $this->find($name);

        return $area instanceof DescribesAutonomy ? $area->autonomyAbout() : $area?->about();
    }

    public function askingAbout(string $name): ?string
    {
        $area = $this->find($name);

        return $area instanceof AsksAboutOwnTexts ? $area->askingAbout() : $this->autonomyAbout($name);
    }

    public function covering(string $name): array
    {
        $area = $this->find($name);

        return $area instanceof NarrowsArea ? [$name, $area->within()] : [$name];
    }

    public function autonomySigned(string $name): bool
    {
        $area = $this->find($name);

        return $area === null || $area instanceof SignsAutonomy;
    }

    /**
     * Oblast registru se třídou `$class` (téma šablony je třída, {@see MessageTemplate::topic()}), nebo `null`, když ji
     * registr nezná: taková zpráva má téma neznámé a drží ji každý zákaz (review #1408 L1).
     *
     * @param  class-string<TemplateArea>  $class
     */
    public function ofClass(string $class): ?TemplateArea
    {
        foreach ($this->all() as $area) {
            if ($area::class === $class) {
                return $area;
            }
        }

        return null;
    }

    protected function kind(): string
    {
        return 'Oblast zprávy';
    }

    protected function type(): string
    {
        return TemplateArea::class;
    }
}
