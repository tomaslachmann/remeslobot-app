<?php

namespace App\Domain\Notebook\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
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
 * i s připomínkou. Text záznamu jsou volná slova řemeslníka a může zákazníka jmenovat; prázdný záznam databáze
 * nedrží a kód textu nerozumí (ADR 0041), takže nejde smazat jen jméno. Záznamy bez zakázky a jméno seznamu u jiných
 * záznamů zůstanou: ke člověku je nic neváže.
 *
 * Zápis záznamu k zakázce drží jejího zákazníka zamčeného ({@see AddNotebookEntry}, {@see JobCustomer::shareForText()}),
 * takže během výmazu žádný nepřibude. Zakázky krok nezamyká: stačí zámek člověka, který výmaz drží.
 *
 * Seznam i text zmizí i ze vstupu příkazu {@see AddNotebookEntry} (#1570); `jobId` ve vstupu a `entry_id` ve výsledku
 * zůstanou a drží vazbu záznamu na zakázku, kterou nic nemění. U zakázky, která mezitím přešla na jiného zákazníka,
 * zmizí ze vstupů z doby, kdy byla vymazaného ({@see JobTenures}); záznam sám patří zakázce nového zákazníka a zůstane.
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
        self::entries($personIds)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        self::entries($personIds)->delete();
        foreach ($this->tenures->ofPersons($personIds) as $tenure) {
            InvocationInput::redact($context, AddNotebookEntry::class, ['jobId' => $tenure->jobIds], during: $tenure->period);
        }
    }

    /**
     * @param  list<string>  $personIds
     * @return Builder<NotebookEntry>
     */
    private static function entries(array $personIds): Builder
    {
        return NotebookEntry::query()->whereIn('job_id', Job::query()->whereIn('customer_person_id', $personIds)->select('id'));
    }
}
