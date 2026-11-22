<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\SchemaBudget;
use App\Domain\Ai\Tool;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnAnswer;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Katalog nástrojů parťáka (pod {@see AssistantServiceProvider::TOOLS}): každý nástroj má režimy
 * ({@see TurnTool::modes()}) a definici se `strict` ({@see Tool::$strict}). Chyba registrace je
 * nástroj, jehož definice pro model má jiné jméno než modul, a režim, jehož strict schémata se
 * nevejdou do rozpočtu jednoho requestu ({@see SchemaBudget}, H5, návrh §1.7). Rozpočet se počítá
 * pro každý request zvlášť: request s nástroji režimu a vynucené volání se schématem odpovědi
 * ({@see AnswerSchemaTool}), které jde bez strict nástrojů.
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
            $this->assertFits("Nástroje režimu {$mode->value} se nevejdou", $this->budget($mode));
            foreach ($this->answerBudgets($mode) as $name => $budget) {
                $this->assertFits("Vynucená odpověď {$name} režimu {$mode->value} se nevejde", $budget);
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
     * Nástroje, které tah dostane: nástroje jeho režimu bez těch, které se mu podle stavu firmy nenabízejí
     * ({@see ConditionalOffer}). Rozpočet schémat a verze agenta počítají se všemi nástroji režimu.
     *
     * @return list<TurnTool>
     */
    public function forTurn(AssistantTurn $turn): array
    {
        return array_values(array_filter(
            $this->forMode($turn->mode),
            fn (TurnTool $tool) => ! $tool instanceof ConditionalOffer || $tool->offered($turn),
        ));
    }

    /**
     * Rozpočet strict schémat requestu s nástroji režimu. Schéma odpovědi nástroje na odpověď se vedle
     * strict nástrojů neposílá ({@see answerBudgets()}), proto se k tomuto rozpočtu nepřičítá.
     *
     * TODO(#625, #628): až pole `reply_customer` budou nullable, přepočítat, kolik unionů request unese
     * (`SchemaCounts` počítá `anyOf` jako jeden union bez ohledu na počet členů).
     */
    public function budget(AssistantMode $mode): SchemaBudget
    {
        return SchemaBudget::of(array_map(fn (TurnTool $tool) => $tool->definition(), $this->forMode($mode)));
    }

    /**
     * Schéma odpovědi nástroje na odpověď: jeho parametry, jedno odvození pro rozpočet i vynucené volání.
     */
    public function answerSchema(AnswerSchemaTool $tool): OutputSchema
    {
        $definition = $tool->definition();

        return new OutputSchema($definition->name, $definition->parametersSchema);
    }

    /**
     * Rozpočty vynucených volání se schématem odpovědi, podle jména nástroje: každé jde jen se schématem,
     * bez strict nástrojů ({@see TurnAnswer}). Prázdné = režim nástroj na odpověď nemá.
     *
     * @return array<string, SchemaBudget>
     */
    public function answerBudgets(AssistantMode $mode): array
    {
        $budgets = [];
        foreach ($this->forMode($mode) as $tool) {
            if ($tool instanceof AnswerSchemaTool) {
                $budgets[$tool->name()] = SchemaBudget::of([], $this->answerSchema($tool));
            }
        }

        return $budgets;
    }

    private function assertFits(string $what, SchemaBudget $budget): void
    {
        $violations = $budget->violations();
        if ($violations !== []) {
            throw new LogicException("{$what} do rozpočtu schémat: ".implode('; ', $violations).'.');
        }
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
