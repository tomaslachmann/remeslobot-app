<?php

namespace App\Domain\Drawer\Sections\StepLog\Silence;

use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Thinking\ThinkingLog;
use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Time\LocalDate;

/**
 * Mlčení složené za den pro přihrádku Co udělala Bára (#197, zakladatel 3. 11. 2026: „Složene za den“): den, kdy
 * Bára zvažovala, je jeden řádek „zvažovala N×, mlčela M×“ a jde rozbalit na jednotlivá mlčení a „podívám se znovu“.
 * Mlčení nemá krok ani místo v rozhovoru, takže ho na rozdíl od kroků deníku vidí každý aktivní člen firmy.
 * U koho Bára mlčela, říká subjekt rozhodnutí; místnost zákazníka k němu najde modul subjektu jako u návrhů.
 *
 * @phpstan-import-type Day from ThinkingLog
 */
final readonly class SilentDays
{
    public function __construct(private ThinkingLog $thinking, private TurnSubjects $turnSubjects, private ProposalSubjects $subjects) {}

    /** Nejvýš `$limit` dnů se zvažováním před dnem `$before` (bez něj od posledního), od nejnovějšího. */
    public function page(int $limit, ?LocalDate $before): SilentDaysPage
    {
        $found = $this->thinking->days(Company::current()->timezone->name, $before === null ? null : (string) $before, $limit + 1);
        $days = array_slice($found, 0, $limit);

        return new SilentDaysPage($days, $this->rooms($days), count($found) > $limit ? $days[$limit - 1]['date'] : null);
    }

    /**
     * Místnost zákazníka a její člověk u rozhodnutí dnů `$days`, jeden dotaz na druh subjektu; rozhodnutí nad
     * subjektem bez zákazníka (firma) chybí.
     *
     * @param  list<Day>  $days
     * @return array<string, array{room_id: string, customer: Person|null}> podle ID rozhodnutí
     */
    private function rooms(array $days): array
    {
        $decisions = array_merge(...array_column($days, 'decisions'));
        $subjectIds = [];
        foreach ($decisions as $decision) {
            $subjectIds[$decision['subject_type']][$decision['subject_id']] = $decision['subject_id'];
        }
        $ofSubjects = [];
        foreach ($subjectIds as $type => $ids) {
            $ofSubjects[$type] = $this->subjects->get($this->turnSubjects->get($type)->proposalSubject())->roomIds(array_values($ids));
        }
        $roomIds = [];
        foreach ($decisions as $decision) {
            $roomId = $ofSubjects[$decision['subject_type']][$decision['subject_id']] ?? null;
            if ($roomId !== null) {
                $roomIds[$decision['id']] = $roomId;
            }
        }
        $rooms = RoomCustomer::ofRooms(array_values(array_unique($roomIds)));

        return array_filter(array_map(fn (string $roomId) => $rooms[$roomId] ?? null, $roomIds), is_array(...));
    }
}
