<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Rules\Kinds\NeverInitiate\MessageAreas;
use App\Support\Registry\NamedRegistry;
use App\Support\Registry\UniqueNames;
use LogicException;

/**
 * Registr oblastí zpráv ({@see TemplateArea}, pod {@see RoomsServiceProvider::TEMPLATE_AREAS}). Z něj berou oblasti
 * dohoda „nikdy nezahajuj“ ({@see MessageAreas}) i nástroj, kterým Bára u vlastního textu oblast označí (#260).
 *
 * Výklad: není {@see NamedRegistry}, protože šablona oblast vrací jako třídu (`MessageTemplate::area()`) a výchozí
 * oblast zpráv v jádru šablon by z ní dělala odkaz jádra na modul registru. Jména jsou jedinečná stejně
 * ({@see UniqueNames}). TODO(#58): po zařazení každé šablony výslovně přejít na `NamedRegistry`.
 */
final readonly class TemplateAreas implements MessageAreas
{
    /** @var array<string, TemplateArea> */
    private array $areas;

    /** @param  iterable<mixed>  $areas  moduly pod tagem; jiná třída je chyba registrace */
    public function __construct(iterable $areas)
    {
        $typed = [];
        foreach ($areas as $area) {
            $typed[] = $area instanceof TemplateArea ? $area : throw new LogicException(sprintf('Oblast zprávy %s neimplementuje %s.', get_debug_type($area), TemplateArea::class));
        }
        $this->areas = UniqueNames::index($typed, fn (TemplateArea $area) => $area->name(), 'Oblast zprávy');
    }

    public function names(): array
    {
        return array_keys($this->areas);
    }

    public function about(string $name): ?string
    {
        return $this->find($name)?->about();
    }

    public function find(string $name): ?TemplateArea
    {
        return $this->areas[$name] ?? null;
    }

    /**
     * Oblast registru se třídou `$class` (téma šablony je třída, {@see MessageTemplate::topic()}), nebo `null`, když ji
     * registr nezná: taková zpráva má téma neznámé a drží ji každý zákaz (review #1408 L1).
     *
     * @param  class-string<TemplateArea>  $class
     */
    public function ofClass(string $class): ?TemplateArea
    {
        foreach ($this->areas as $area) {
            if ($area::class === $class) {
                return $area;
            }
        }

        return null;
    }
}
