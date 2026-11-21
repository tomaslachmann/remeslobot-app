<?php

namespace App\Domain\Assistant\Context\Dossier\Subjects\Room;

use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Context\OpenJobs\OpenJobBriefs;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Events\CueSubject;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Touched;
use App\Domain\People\Person;
use App\Domain\People\Roles\RoleAssignment;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rules\RuleTarget;

/**
 * Člověk přes svou místnost: kdo to je a jeho otevřené zakázky, jak je zná řemeslník (i ty, které
 * čekají na jeho kontrolu, #738, s příznakem `under_review`). Přiřazená místnost se čte jako ta, do které patří (#619).
 *
 * TODO(#260): skupina stálý/nový, až bude výpočet skupiny. TODO(#56): oslovení (vokativ), až ho
 * člověk bude mít potvrzené.
 */
final readonly class RoomDossier implements DossierSubject
{
    public function __construct(private CustomerJobs $jobs, private JobsUnderReview $reviews) {}

    public function name(): string
    {
        return CueSubject::ROOM;
    }

    public function focus(string $subjectId): array
    {
        $room = RoomRedirect::resolve($subjectId);
        $person = $room->person_id === null ? null : Person::query()->with('roles')->find($room->person_id);
        $roles = $person === null ? [] : array_values($person->roles->map(fn (RoleAssignment $role) => $role->role)->all());

        return [
            'who' => [
                // Místnost bez člověka (skryté číslo): Bára ví jen, že jí někdo psal.
                'person' => $person === null ? null : [
                    'name' => $person->display_name,
                    'roles' => array_map(fn ($role) => $role->value, $roles),
                    'reply_mode' => $person->reply_mode->value,
                    'has_contact' => $person->hasContact(),
                    // Zákaz kontaktu (#1038): zákazník nechce, aby mu Bára sama psala; zrušit ho smí jen on.
                    'contact_refused' => $person->contact_refused,
                ],
                'open_jobs' => $this->openJobs($person?->id),
            ],
            // Kroky a rozhodnutí z místností, které řemeslník do této přiřadil (stejně jako návrhy, #619).
            'subject_ids' => RoomRedirect::merged($room->id),
            'person_id' => $person?->id,
            'job_id' => null,
            'room_id' => $room->id,
            'proposal_subject' => new SubjectRef(RoomSubject::NAME, $room->id),
            'memory' => $person === null ? [] : [new Touched(MemorySubject::Person, $person->id)],
            'rule_target' => new RuleTarget($person?->id, roles: $roles),
        ];
    }

    /**
     * Otevřené zakázky člověka, jak je zná řemeslník; ta, která čeká na jeho kontrolu (#738), to nese,
     * ať Bára ví, že na ni u zákazníka nenaváže. U poptávky je i zápis Báry z rozhovoru (`enquiry_brief`, #1200):
     * z toho, co je otevřené a na kom to stojí, pozná, kdy se ozvat (zákazník slíbil fotky a dva dny nic).
     *
     * @return list<array<string, mixed>>
     */
    private function openJobs(?string $personId): array
    {
        $jobs = $this->jobs->forTradesman()->open($personId);
        $held = $this->reviews->among(array_column($jobs, 'id'));

        return array_map(fn (array $job): array => [...$job, ...(in_array($job['id'], $held, true) ? ['under_review' => true] : [])], OpenJobBriefs::attach($jobs));
    }
}
