<?php

namespace App\Domain\Drawer\Sections\Notebook;

use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Notebook\NotebookRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Notebook\Actions\ChangeNotebookEntryState;
use App\Domain\Notebook\NotebookEntry;

/**
 * Přihrádka Zápisník, jak ji čte aplikace (#1584, story #70): seznamy, které si řemeslník nebo Bára pojmenovali
 * („Nákup“, „Půjčovna“…), každý s otevřenými věcmi napřed a hotovými na konci. Seznamy nejsou pevné druhy (zakladatel
 * 18. 12. 2026: „volné seznamy“): přihrádka je jen seskupí podle jména, které záznamy nesou; jména pohledů Nákup,
 * Úkoly, Připomínky tu proto nejsou. Jen čtení; zapisuje a ruší Bára, ťuknutí odškrtává stejnou akcí
 * ({@see ChangeNotebookEntryState}). Zrušené věci se neukazují. Čte ve firmě
 * z `CompanyContext::run()` volajícího; firmu drží RLS.
 */
final class Notebook
{
    /** Kolik naposledy odškrtnutých věcí přihrádka ukáže ve všech seznamech dohromady; další jsou ve výpisu druhu `notebook`. */
    public const int DONE_LIMIT = 100;

    /**
     * Seznamy s otevřenými věcmi napřed (podle jména bez ohledu na velikost písmen), pak seznamy jen s hotovými.
     * Věci seznamu jdou od nejstarší otevřené (jak se zapisovaly), pak hotové od naposledy odškrtnuté.
     *
     * @return array{lists: list<array{name: string, open_count: int, done_count: int, entries: list<array{entry: string, text: string, amount: string|null, state: string, origin: string, job: string|null, job_title: string|null, version: int}>}>}
     */
    public function overview(): array
    {
        $open = NotebookEntry::query()->with('job')->where('state', NotebookEntry::OPEN)->orderBy('created_at')->orderBy('id')->get();
        $done = NotebookEntry::query()->with('job')->where('state', NotebookEntry::DONE)->orderByDesc('updated_at')->orderByDesc('id')->limit(self::DONE_LIMIT)->get();

        /** @var array<string, array{name: string, open_count: int, done_count: int, entries: list<array{entry: string, text: string, amount: string|null, state: string, origin: string, job: string|null, job_title: string|null, version: int}>}> $lists */
        $lists = [];
        // Seznam jen s hotovými, který se do omezeného výběru nevešel, v přihrádce zůstane s počtem a bez věcí.
        foreach (NotebookEntry::query()->where('state', NotebookEntry::DONE)->selectRaw('list, count(*) as total')->groupBy('list')->get() as $row) {
            $lists[$row->list] = ['name' => $row->list, 'open_count' => 0, 'done_count' => self::number($row->getAttribute('total')), 'entries' => []];
        }
        foreach ($open->concat($done) as $entry) {
            $list = $lists[$entry->list] ?? ['name' => $entry->list, 'open_count' => 0, 'done_count' => 0, 'entries' => []];
            $list['open_count'] += $entry->state === NotebookEntry::OPEN ? 1 : 0;
            $list['entries'][] = self::entry($entry);
            $lists[$entry->list] = $list;
        }
        $sorted = array_values($lists);
        usort($sorted, fn (array $a, array $b) => [$b['open_count'] > 0, mb_strtolower($a['name'])] <=> [$a['open_count'] > 0, mb_strtolower($b['name'])]);

        return ['lists' => $sorted];
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Věc seznamu tak, jak ji vrací přihrádka i ťuknutí: adresa záznamu šuplíku, text, množství s jednotkou, stav,
     * původ, zakázka (adresa a název) a verze.
     *
     * @return array{entry: string, text: string, amount: string|null, state: string, origin: string, job: string|null, job_title: string|null, version: int}
     */
    public static function entry(NotebookEntry $entry): array
    {
        return [
            'entry' => (new RecordAddress(NotebookRecordKind::NAME, $entry->id))->toString(),
            'text' => $entry->text,
            'amount' => $entry->amount(),
            'state' => $entry->state,
            'origin' => $entry->origin,
            'job' => $entry->job_id === null ? null : (new RecordAddress(JobsRecordKind::NAME, $entry->job_id))->toString(),
            'job_title' => $entry->job?->title,
            'version' => $entry->version,
        ];
    }
}
