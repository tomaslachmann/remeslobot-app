<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Actions\Rejection;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\ConversationServiceProvider;
use App\Domain\Conversation\EntryAuthor;
use App\Support\Registry\NamedRegistry;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Registr druhů záznamů rozhovoru (pod {@see ConversationServiceProvider::KINDS}). Při zápisu druh
 * přichází ze vstupu příkazu, proto neznámý druh je odmítnutí ({@see get()}); uložený řádek
 * s druhem bez modulu je chyba nasazení ({@see stored()}).
 *
 * @extends NamedRegistry<EntryKind>
 */
final class EntryKinds extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Druh záznamu rozhovoru';
    }

    protected function type(): string
    {
        return EntryKind::class;
    }

    /**
     * Jména druhů záznamů, které píše `$author` (říká to modul druhu). Jediné místo, kde se
     * rozhoduje, co je zpráva řemeslníka a co věc parťáka.
     *
     * @return list<string>
     */
    public function writtenBy(EntryAuthor $author): array
    {
        return array_values(array_map(
            fn (EntryKind $kind) => $kind->name(),
            array_filter($this->all(), fn (EntryKind $kind) => $kind->author() === $author),
        ));
    }

    /**
     * Jména druhů od systému, jejichž záznam smí být vstupem tahu ({@see SystemInput}).
     *
     * @return list<string>
     */
    public function systemInputs(): array
    {
        return array_values(array_map(
            fn (EntryKind $kind) => $kind->name(),
            array_filter($this->all(), fn (EntryKind $kind) => $kind instanceof SystemInput),
        ));
    }

    /**
     * Zúží záznamy rozhovoru `$entries` na vstupy tahu: co napsal řemeslník a výsledky karet, které tah spouštějí.
     *
     * @param  Builder<ConversationEntry>  $entries
     * @return Builder<ConversationEntry>
     */
    public function inputs(Builder $entries): Builder
    {
        return $entries->where(fn (Builder $inputs) => $inputs->whereIn('kind', $this->writtenBy(EntryAuthor::Tradesman))->orWhere(
            fn (Builder $system) => $system->whereIn('kind', $this->systemInputs())->whereJsonContains('body', [SystemInput::STARTS_TURN => true]),
        ));
    }

    /**
     * Jména druhů, které model v historii rozhovoru nedostane jako záznam ({@see OutsideHistory}).
     *
     * @return list<string>
     */
    public function outsideHistory(): array
    {
        return array_values(array_map(
            fn (EntryKind $kind) => $kind->name(),
            array_filter($this->all(), fn (EntryKind $kind) => $kind instanceof OutsideHistory),
        ));
    }

    /**
     * Jména druhů stranou řeči ({@see Aside}): do okna historie ani do prahu shrnutí se nepočítají.
     *
     * @return list<string>
     */
    public function asides(): array
    {
        return $this->asideNames(null);
    }

    /**
     * Jména druhů stranou řeči jedné skupiny ({@see AsideGroup}), každá skupina má v okně vlastní strop.
     *
     * @return list<string>
     */
    public function asidesOf(AsideGroup $group): array
    {
        return $this->asideNames($group);
    }

    /** @return list<string> */
    private function asideNames(?AsideGroup $group): array
    {
        return array_values(array_map(
            fn (EntryKind $kind) => $kind->name(),
            array_filter($this->all(), fn (EntryKind $kind) => $kind instanceof Aside && ($group === null || $kind->group() === $group)),
        ));
    }

    /** Modul druhu uloženého záznamu; chybějící modul je `LogicException`, ne odmítnutí čtenáře. */
    public function stored(string $name): EntryKind
    {
        return $this->find($name) ?? throw parent::missing($name);
    }

    protected function missing(string $name): Throwable
    {
        return new Rejection('unknown_entry_kind', "Druh záznamu rozhovoru {$name} neexistuje.");
    }
}
