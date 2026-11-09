<?php

namespace App\Domain\Assistant\Sources;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Support\Registry\NamedRegistry;

/**
 * Registr zdrojů tahu (pod {@see AssistantServiceProvider::SOURCES}). Podnět bez modulu je chyba registrace.
 *
 * @extends NamedRegistry<TurnSource>
 */
final class TurnSources extends NamedRegistry
{
    public function of(AssistantTurn $turn): TurnSource
    {
        return $this->get($turn->trigger);
    }

    /**
     * Vstupy subjektu, které přibyly po `$afterId` (výlučně) za běhu tahu (#844). Bere je jen režim
     * s {@see TurnMode::takesInputsMidTurn()}; navazující tahy běží v režimech zákazníka, kde ne.
     * Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * @param  list<string>  $channels  kanály, které režim tahu zpracovává
     */
    public function inputsAfter(AssistantTurn $turn, TurnSubject $subject, array $channels, string $afterId): TurnInputs
    {
        return $subject->inputs($turn->subjectId, $channels, $afterId);
    }

    /**
     * Podněty tahů, které jen navazují na vyřízené vstupy ({@see TurnSource::followsUp()}).
     *
     * @return list<string>
     */
    public function followingUp(): array
    {
        return array_values(array_map(fn (TurnSource $source) => $source->name(), array_filter($this->all(), fn (TurnSource $source) => $source->followsUp())));
    }

    protected function kind(): string
    {
        return 'Zdroj tahu';
    }

    protected function type(): string
    {
        return TurnSource::class;
    }
}
