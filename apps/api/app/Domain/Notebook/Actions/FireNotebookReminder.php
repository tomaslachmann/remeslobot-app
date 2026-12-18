<?php

namespace App\Domain\Notebook\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Company;
use App\Domain\Notebook\NotebookEntry;
use App\Domain\Notebook\Reminders\Recurrence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Posune připomínku záznamu Zápisníku po odeslaném upozornění (#300, `notebook:reminders`): opakovaná dostane další
 * výskyt, jednorázová o čas přijde. Akce počítá s tím, že upozornění už odešlo (oznámení má vlastní klíč), a je jen
 * účetnictví času. Záznam, který mezitím změnil stav nebo čas (odškrtnutý, zrušený, přepsaný), nechá být, takže každý
 * výskyt se posune nejvýš jednou. Nic neposílá a nikoho se netýká: čas hlídá kód, ne model.
 */
final readonly class FireNotebookReminder implements Action, Free
{
    /** `$dueAt` je čas připomínky, na který přišla řada; podle něj akce pozná, že už byla provedena. */
    public function __construct(public string $entryId, public CarbonImmutable $dueAt) {}

    public function handle(ActionContext $context): array
    {
        $entry = LockedAggregate::find(NotebookEntry::class, $this->entryId);
        $current = $entry->remind_at;
        if ($entry->state !== NotebookEntry::OPEN || $current === null || ! $current->equalTo($this->dueAt)) {
            return ['entry_id' => $entry->id, 'advanced' => false];
        }
        $recurrence = $entry->recurrence === null ? null : Recurrence::fromArray($entry->recurrence);
        $next = $recurrence?->after($current, CarbonImmutable::now(), Company::current()->timezone);
        DB::table('notebook_entries')->where('id', $entry->id)->update([
            'remind_at' => $next?->toIso8601String(), 'recurrence' => $next === null ? null : DB::raw('recurrence'), 'updated_at' => now(), 'version' => DB::raw('version + 1'),
        ]);

        return ['entry_id' => $entry->id, 'advanced' => true, 'next' => $next?->toIso8601String()];
    }
}
