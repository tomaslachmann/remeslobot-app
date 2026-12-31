<?php

namespace App\Domain\Assistant\Subjects\Room;

use App\Domain\Actions\Actions;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Assistant\Tools\OpensEnquiry;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Informing\About;
use App\Domain\Rooms\RoomCustomer;

/**
 * Poptávka, kterou založil tah nad zprávami obou lidí, po vrácení přiřazení zůstane (rozhodnutí
 * zakladatele 14. 11. 2026, #738: „Ukázat ke kontrole“). Řemeslník dostane kartu, že vznikla ze
 * zprávy jiného člověka, a Bára na ni do jeho rozhodnutí nenaváže ({@see JobsUnderReview}).
 *
 * Kterou poptávku tah založil, se čte ze záznamu akce {@see OpenEnquiry} pod klíčem, který říká
 * nástroj ({@see OpensEnquiry}), nic se nedomýšlí z textu. Karta je jedna na zakázku: opakované
 * zpracování ani další vrácení druhou nezaloží, ani když řemeslník první už rozhodl.
 */
final readonly class ReturnedEnquiries
{
    /** Text karty podle popisu volby zakladatele; za dvojtečkou název poptávky. */
    private const string TEXT = 'Tahle poptávka vznikla ze zprávy jiného člověka, zkontroluj: %s';

    public function __construct(
        private TurnJournal $journal,
        private TurnTools $tools,
        private TurnModes $modes,
        private Actions $actions,
        private RoomReturnNotice $notice,
        private JobsUnderReview $reviews,
    ) {}

    /** Ke každé poptávce, kterou tah `$turn` nad vráceným vstupem založil, kartu ke kontrole v místnosti `$target`. */
    public function review(StoredEvent $event, string $target, AssistantTurn $turn): void
    {
        $actor = $this->modes->of($turn->mode)->actor($turn);
        $customer = RoomCustomer::of($target);
        $steps = $this->journal->steps($turn);
        foreach (array_filter($this->tools->all(), fn ($tool) => $tool instanceof OpensEnquiry) as $tool) {
            foreach ($steps->callKeys($tool->name()) as $callKey) {
                $jobId = $this->actions->completed($actor, OpenEnquiry::class, $tool->enquiryKey($callKey))?->data['job_id'] ?? null;
                $job = is_string($jobId) ? Job::query()->find($jobId) : null;
                // Zakázku, kterou řemeslník mezitím dal jinému člověku, už vyřešil: karta by u Jany byla šum.
                if ($job !== null && $job->customer_person_id === $customer && ! $this->reviews->raised($job->id)) {
                    $this->notice->raise($event, $target, sprintf(self::TEXT, $job->title), JobsUnderReview::key($job->id), About::noArea()->waiting());
                }
            }
        }
    }
}
