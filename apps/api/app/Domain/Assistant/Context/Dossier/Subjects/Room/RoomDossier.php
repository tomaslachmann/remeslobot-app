<?php

namespace App\Domain\Assistant\Context\Dossier\Subjects\Room;

use App\Domain\Assistant\Context\Contact\ContactFact;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Context\OpenJobs\OpenJobBriefs;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Touched;
use App\Domain\People\Groups\PersonGroups;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Person;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rules\RuleTargets;
use App\Support\Time\IsoTimeRange;

/**
 * Člověk přes svou místnost: kdo to je a jeho otevřené zakázky, jak je zná řemeslník (i ty, které
 * čekají na jeho kontrolu, #738, s příznakem `under_review`). Přiřazená místnost se čte jako ta, do které patří (#619).
 *
 * Skupina stálý/nový (#260 b2) je z cíle dohod ({@see RuleTargets::of()}).
 */
final readonly class RoomDossier implements DossierSubject
{
    public function __construct(private CustomerJobs $jobs, private JobsUnderReview $reviews, private ContactFact $contact, private RuleTargets $targets) {}

    public function name(): string
    {
        return CueSubject::ROOM;
    }

    public function jobId(string $subjectId): ?string
    {
        return null;
    }

    public function focus(string $subjectId): array
    {
        $room = RoomRedirect::resolve($subjectId);
        $person = $room->person_id === null ? null : Person::query()->with(['roles', 'identifiers'])->find($room->person_id);
        $target = $this->targets->of($person === null ? null : Person::ref($person->id));

        return [
            'who' => [
                // Místnost bez člověka (skryté číslo): Bára ví jen, že jí někdo psal.
                'person' => $person === null ? null : [
                    'name' => $person->display_name,
                    // Oslovení, které řemeslník řekl nebo potvrdil (#56): Bára jím zákazníka osloví, sama ho ze jména
                    // neskládá. Dokud potvrzené není, klíč chybí.
                    ...$person->confirmedVocative(),
                    'roles' => $person->roles->map(fn ($role) => $role->role->value)->values()->all(),
                    'groups' => array_map(fn ($group) => $group->value, PersonGroups::of($person)),
                    'reply_mode' => $person->reply_mode->value,
                    // Co o něm Bára ví a kudy mu jde psát (#1995): z toho pozná, na co se ho doptat (write_customer).
                    'contact' => $this->contact->of($person),
                    // Zákaz kontaktu (#1038): zákazník nechce zprávy od Báry, Hlídač mu zprávu nenavrhuje.
                    'contact_refused' => $person->contact_refused,
                    // Stížnost u poskytovatele (#1594): člověk označil zprávu od nás na tomto kontaktu jako spam, tam už
                    // nic neodejde a `contact` ho nepočítá. Čas stížnosti, ať Bára nehlásí starou znovu. Bez stížnosti klíč chybí.
                    // Stížnost patří adrese (#244): u adresy přidané po někom jiném si stěžoval ten, kdo ji měl tehdy.
                    ...(($complaints = $this->complaints($person)) === [] ? [] : ['spam_complaints' => $complaints]),
                ],
                'open_jobs' => $this->openJobs($person?->id),
            ],
            // Kroky a rozhodnutí z místností, které řemeslník do této přiřadil (stejně jako návrhy, #619).
            'subject_ids' => RoomRedirect::merged($room->id),
            'person_id' => $person?->id,
            'job_id' => $this->jobId($subjectId),
            'room_id' => $room->id,
            'proposal_subject' => new SubjectRef(RoomSubject::NAME, $room->id),
            'memory' => $person === null ? [] : [new Touched(MemorySubject::Person, $person->id)],
            'rule_target' => $target,
        ];
    }

    /**
     * Stížnosti člověka jako `{type, at}`, čas v pásmu firmy (jako jinde ve složce).
     *
     * @return list<array{type: string, at: string}>
     */
    private function complaints(Person $person): array
    {
        $timezone = Company::current()->timezone;

        return array_values(array_filter($person->complainedIdentifiers()->map(fn (PersonIdentifier $identifier): ?array => $identifier->complained_at === null ? null : [
            'type' => $identifier->type,
            'at' => IsoTimeRange::instantIn($identifier->complained_at, $timezone),
        ])->all()));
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
