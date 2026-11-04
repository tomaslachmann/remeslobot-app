<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\Tool;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Katalog nástrojů parťáka (pod {@see AssistantServiceProvider::TOOLS}): každý nástroj má režimy
 * ({@see TurnTool::modes()}) a definici se `strict` ({@see Tool::$strict}). Chyba registrace je
 * nástroj, jehož definice pro model má jiné jméno než modul, a režim, jehož strict schémata se
 * nevejdou do rozpočtu jednoho requestu ({@see SchemaBudget}, H5, návrh §1.7).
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

        foreach (AssistantMode::cases() as $mode) {
            $violations = $this->budget($mode)->violations();
            if ($violations !== []) {
                throw new LogicException("Nástroje režimu {$mode->value} se nevejdou do rozpočtu schémat: ".implode('; ', $violations).'.');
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

    /**
     * Rozpočet strict schémat requestu s nástroji režimu.
     *
     * TODO(#214): až režim pošle vedle nástrojů schéma odpovědi (`reply_customer`, 7–8 unionů,
     * návrh §1.7), musí ho rozpočet započítat (`SchemaBudget::of(…, $outputSchema)`).
     */
    public function budget(AssistantMode $mode): SchemaBudget
    {
        return SchemaBudget::of(array_map(fn (TurnTool $tool) => $tool->definition(), $this->forMode($mode)));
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
