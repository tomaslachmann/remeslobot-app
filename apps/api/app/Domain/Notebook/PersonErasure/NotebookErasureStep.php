<?php

namespace App\Domain\Notebook\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Notebook\Reminders\SendReminders;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;

/**
 * Krok výmazu člověka pro Zápisník (#1569, ADR 0040): záznamy u jeho zakázek se smažou celé, v kterémkoli stavu
 * i s připomínkou. Text záznamu jsou volná slova řemeslníka a může zákazníka jmenovat; prázdný záznam databáze
 * nedrží a kód textu nerozumí (ADR 0041), takže nejde smazat jen jméno. Záznamy bez zakázky a jméno seznamu u jiných
 * záznamů zůstanou: ke člověku je nic neváže.
 *
 * Zápis záznamu k zakázce drží jejího zákazníka zamčeného ({@see AddNotebookEntry}, {@see JobCustomer::shareForText()}),
 * takže během výmazu žádný nepřibude. Zakázky krok nezamyká: stačí zámek člověka, který výmaz drží.
 *
 * TODO(#1570): odeslaná připomínka záznamu zůstává jako oznámení řemeslníkovi (`notice` nad subjektem `notebook_entry`,
 * {@see SendReminders}) s textem záznamu a po smazání záznamu vede jen na jeho ID. Vazbu na zakázku dál drží záznam
 * příkazu {@see AddNotebookEntry} (`jobId` ve vstupu, `entry_id` ve výsledku; zakázku záznamu nic nemění): redakce
 * vstupů z něj ID záznamů zjistí a text oznámení i svého vstupu vyčistí.
 */
final readonly class NotebookErasureStep implements ErasureStep
{
    public function name(): string
    {
        return 'notebook';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        NotebookEntry::query()->whereIn('job_id', Job::query()->whereIn('customer_person_id', $personIds)->select('id'))->delete();
    }
}
