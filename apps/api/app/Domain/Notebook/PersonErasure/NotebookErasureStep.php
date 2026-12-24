<?php

namespace App\Domain\Notebook\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\Notebook\Actions\AddNotebookEntry;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Notebook\Reminders\SendReminders;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\Person;
use Illuminate\Support\Facades\DB;

/**
 * Krok výmazu člověka pro Zápisník (#1569, ADR 0040): záznamy u jeho zakázek, u zakázky, která mezitím
 * přešla na jiného zákazníka, ty z doby, kdy byla jeho ({@see JobTenures}, #1570), a záznamy, které o něm jsou, se
 * smažou celé, v kterémkoli stavu i s připomínkou ({@see NotebookEntry::ofPersons()}). Text záznamu jsou volná
 * slova řemeslníka a může zákazníka jmenovat; prázdný záznam databáze nedrží a kód textu nerozumí (ADR 0041), takže
 * nejde smazat jen jméno. Záznamy bez zakázky, u kterých nikdo uvedený není, a jméno seznamu u jiných záznamů
 * zůstanou: ke člověku je nic neváže.
 *
 * Zápis záznamu drží zamčené lidi, o kterých je, i zákazníka zakázky ({@see AddNotebookEntry},
 * {@see JobCustomer::shareForText()}), takže během výmazu žádný nepřibude. Zakázky krok nezamyká: stačí zámek
 * člověka, který výmaz drží.
 *
 * Seznam i text zmizí i ze vstupu příkazu {@see AddNotebookEntry} (#1570); `jobId` ve vstupu a `entry_id` ve výsledku
 * zůstanou a drží vazbu záznamu na zakázku, kterou nic nemění. Vstup se pozná podle zakázky, podle smazaného záznamu
 * a podle lidí ve vstupu (`personIds`), takže zmizí i text odmítnutého pokusu. U zakázky, která mezitím přešla na
 * jiného zákazníka, zmizí ze vstupů z doby, kdy byla vymazaného.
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
        NotebookEntry::ofPersons($personIds)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        /** @var list<string> $entryIds */
        $entryIds = NotebookEntry::ofPersons($personIds)->orderBy('id')->pluck('id')->all();
        // Víc lidí ve vstupu být nemůže: delší `person_ids` odmítne brána nástrojů podle schématu dřív, než příkaz vznikne.
        $about = [];
        foreach (range(0, AddNotebookEntry::PEOPLE_LIMIT - 1) as $position) {
            $about["personIds.{$position}"] = $personIds;
        }
        InvocationInput::redact($context, AddNotebookEntry::class, $about, ['entry_id' => $entryIds]);
        DB::table('notebook_entry_people')->whereIn('entry_id', $entryIds)->orWhereIn('person_id', $personIds)->delete();
        NotebookEntry::query()->whereKey($entryIds)->delete();
        foreach ($this->tenures->ofPersons($personIds) as $tenure) {
            InvocationInput::redact($context, AddNotebookEntry::class, ['jobId' => $tenure->jobIds], during: $tenure->period);
        }
    }
}
