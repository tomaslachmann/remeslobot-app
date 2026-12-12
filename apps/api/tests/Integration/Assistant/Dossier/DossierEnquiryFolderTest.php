<?php

use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Briefs\BriefSide;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Proposals;

/*
 * Složka u poptávky (#1200, upřesnění z 18. 11. 2026 k #1196): čekající karta nese zakázku (`job_id`) a téma
 * rozhodnutí (`topic`), takže Hlídač pozná, že na tu věc už karta čeká, a u poptávky je zápis Báry z #1197
 * (`enquiry_brief`) místo „stavu podkladů“, v místnosti zákazníka i u zakázky.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | čeká karta termínu zakázky | položka `waiting_for_tradesman` má `job_id` zakázky termínu a téma `work_date` |
 * | čeká oznámení bez zakázky a bez tématu | položka klíče `job_id` ani `topic` nemá |
 * | zakázka má zápis | je v `open_jobs` místnosti i v `job_details` zakázky, s označením z kódu |
 * | zakázka zápis nemá | `enquiry_brief` je `null` |
 *
 * „Teď“ je pondělí 9. 11. 2026 8:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 08:00'));
    Proposals::registerTestModules();
    $this->scene = Appointments::scene();
    $this->room = Dossiers::room($this->scene->company, $this->scene->customerId);
});

it('čekající karta termínu nese zakázku a téma, oznámení ani jedno', function () {
    $held = $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Proposals::raise($this->scene->company, 'question', ['kind' => 'appointment_request', 'appointment_id' => $held, 'version' => 1], $this->room);
    Proposals::raise($this->scene->company, 'notice', ['text' => 'Zákazník chce fakturu na firmu.'], $this->room);

    $waiting = Dossiers::of($this->scene->company, CueSubject::ROOM, $this->room)['open_items']['waiting_for_tradesman'];

    expect($waiting)->toHaveCount(2)
        ->and($waiting[0])->toMatchArray(['type' => 'question', 'job_id' => $this->scene->jobId, 'topic' => DecisionTopic::WORK_DATE])
        ->and($waiting[1])->toMatchArray(['type' => 'notice'])
        ->and($waiting[1])->not->toHaveKeys(['job_id', 'topic']);
});

it('zápis poptávky je v místnosti zákazníka i u zakázky, zakázka bez zápisu má `null`', function () {
    $without = Dossiers::of($this->scene->company, CueSubject::ROOM, $this->room);
    Jobs::run($this->scene->company, new KeepEnquiryBrief($this->scene->jobId, 'Vinyl do obýváku.', 'Zákazník slíbil fotky.', BriefSide::Customer));

    $inRoom = Dossiers::of($this->scene->company, CueSubject::ROOM, $this->room)['who']['open_jobs'][0];
    $inJob = Dossiers::of($this->scene->company, CueSubject::JOB, $this->scene->jobId)['who']['job_details'];

    expect($without['who']['open_jobs'][0]['enquiry_brief'])->toBeNull()
        ->and($inRoom['enquiry_brief'])->toBe(['source' => EnquiryBrief::SOURCE, 'about' => 'Vinyl do obýváku.', 'open' => 'Zákazník slíbil fotky.'])
        ->and($inJob['enquiry_brief'])->toBe($inRoom['enquiry_brief'])
        ->and($inJob['company_brief'])->toBeNull()->and($inRoom['company_brief'])->toBeNull();
});
