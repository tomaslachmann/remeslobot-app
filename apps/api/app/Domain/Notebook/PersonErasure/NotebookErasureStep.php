<?php

namespace App\Domain\Notebook\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\PersonErasure\JobTenure;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Notebook\Reminders\SendReminders;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;

/**
 * Krok výmazu člověka pro Zápisník (#1569, ADR 0040): záznamy u jeho zakázek se smažou celé, v kterémkoli stavu
 * i s připomínkou, u zakázky, která mezitím přešla na jiného zákazníka, ty z doby, kdy byla jeho ({@see JobTenures}, #1570). Text záznamu jsou volná slova řemeslníka a může zákazníka jmenovat; prázdný záznam databáze
 * nedrží a kód textu nerozumí (ADR 0041), takže nejde smazat jen jméno. Záznamy bez zakázky a jméno seznamu u jiných
 * záznamů zůstanou: ke člověku je nic neváže.
 *
 * Zápis záznamu k zakázce drží jejího zákazníka zamčeného ({@see AddNotebookEntry}, {@see JobCustomer::shareForText()}),
 * takže během výmazu žádný nepřibude. Zakázky krok nezamyká: stačí zámek člověka, který výmaz drží, a text záznamu se
 * po zápisu nemění.
 *
 * Seznam i text zmizí i ze vstupu příkazu {@see AddNotebookEntry} (#1570); `jobId` ve vstupu a `entry_id` ve výsledku
 * zůstanou a drží vazbu záznamu na zakázku, kterou nic nemění.
 *
 * Odeslanou připomínku záznamu (`notice` nad subjektem `notebook_entry`, {@see SendReminders}) s textem záznamu vyprázdní
 * krok návrhů, i když záznam smazal tento krok dřív (`NotebookEntrySubject::idsOfPersons()`).
 */
final readonly class NotebookErasureStep implements ErasureStep, LocksBeforeErasure
{
    public function __construct(private JobTenures $tenures) {}

    public function name(): string
    {
        return 'notebook';
    }

    /** Záznamy se zamykají před zámky ostatních kroků: krok běží až po kroku návrhů a návrhy se zamykají jako poslední. */
    public function lock(ActionContext $context, array $personIds): void
    {
        self::entries($this->tenures->ofPersons($personIds))->orderBy('id')->lockForUpdate()->get(['id']);
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $tenures = $this->tenures->ofPersons($personIds);
        self::entries($tenures)->delete();
        foreach ($tenures as $tenure) {
            InvocationInput::redact($context, AddNotebookEntry::class, ['jobId' => $tenure->jobIds], during: $tenure->period);
        }
    }

    /**
     * Záznamy, které výmaz smaže; oznámení o jejich připomínce vyprázdní krok návrhů (`NotebookEntrySubject::idsOfPersons()`).
     *
     * @param  list<JobTenure>  $tenures
     * @return Builder<NotebookEntry>
     */
    public static function entries(array $tenures): Builder
    {
        return JobTenures::writtenDuring(NotebookEntry::query(), $tenures);
    }
}
