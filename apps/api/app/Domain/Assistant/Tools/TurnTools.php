<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Registr nástrojů parťáka (pod {@see AssistantServiceProvider::TOOLS}). Nástroj, jehož definice
 * pro model má jiné jméno než modul, je chyba registrace.
 *
 * @extends NamedRegistry<TurnTool>
 */
final class TurnTools extends NamedRegistry
{
    /**
     * @param  iterable<mixed>  $tools
     */
    public function __construct(iterable $tools)
    {
        parent::__construct($tools);

        foreach ($this->all() as $tool) {
            if ($tool->definition()->name !== $tool->name()) {
                throw new LogicException("Nástroj {$tool->name()} má definici se jménem {$tool->definition()->name}.");
            }
        }
    }

    /**
     * Nástroje režimu ve stabilním pořadí podle jména (vrstva 1 je stabilní prefix).
     *
     * @return list<TurnTool>
     */
    public function forMode(AssistantMode $mode): array
    {
        $tools = array_values(array_filter($this->all(), fn (TurnTool $tool) => in_array($mode, $tool->modes(), true)));
        usort($tools, fn (TurnTool $a, TurnTool $b) => strcmp($a->name(), $b->name()));

        return $tools;
    }

    protected function kind(): string
    {
        return 'Nástroj parťáka';
    }

    protected function type(): string
    {
        return TurnTool::class;
    }
}
