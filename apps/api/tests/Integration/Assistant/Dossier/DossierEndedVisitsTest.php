<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Rytmus dne „po návštěvě“ (#76): složka subjektu nese návštěvy, které dnes skončily (`visits_ended_today`),
 * a myslící tah z podnětu `appointment.ended` se podle nich řemeslníka zeptá.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | domluvený termín ještě běží | je v `appointments`, `visits_ended_today` ve složce není |
 * | termín skončil (dnes v pásmu firmy) | je ve `visits_ended_today` s druhem a zakázkou, u člověka i u zakázky; v `appointments` už není |
 * | další den | `visits_ended_today` ve složce není |
 * | práce o dvou částech po konci první | je dál v `appointments`, mezi skončené patří až po konci poslední |
 * | návštěva do 23:30, tah v 0:30 (v UTC týž den) | `visits_ended_today` ve složce není: den je den firmy |
 * | zrušený termín po svém čase | `visits_ended_today` ve složce není |
 * | dvě firmy, každá se skončenou návštěvou | každá vidí jen svou |
 * | 10 minut po konci termínu (`appointment.ended`), model zavolá `ask_for_decision` | podnět nad místností vezme tah, složka tahu nese návštěvu, otázka je kartou řemeslníkovi, zákazníkovi nic neodejde |
 *
 * Termín je středa 11. 11. 2026 9:00–10:00, domlouvá se v pondělí 9. 11. 2026 8:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 08:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

it('návštěva je ve složce až po svém konci a jen do konce dne, u člověka i u zakázky', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $id = $a->agreed(Appointments::slot('2026-11-11 09:00'));

    $this->travelTo(Appointments::at('2026-11-11 09:30'));
    $during = Dossiers::of($a->company, CueSubject::ROOM, $room)['open_items'];

    $this->travelTo(Appointments::at('2026-11-11 10:10'));
    $after = Dossiers::of($a->company, CueSubject::ROOM, $room)['open_items'];
    $ofJob = Dossiers::of($a->company, CueSubject::JOB, $a->jobId)['open_items'];

    $this->travelTo(Appointments::at('2026-11-12 08:00'));
    $nextDay = Dossiers::of($a->company, CueSubject::ROOM, $room)['open_items'];

    expect($during)->toHaveKey('appointments')->not->toHaveKey('visits_ended_today')
        ->and($after)->not->toHaveKey('appointments')
        ->and($after['visits_ended_today'])->toHaveCount(1)
        ->and($after['visits_ended_today'][0])->toMatchArray(['id' => $id, 'state' => 'agreed', 'kind' => 'survey', 'job_id' => $a->jobId])
        ->and($after['visits_ended_today'][0]['parts'])->toHaveCount(1)
        ->and($ofJob['visits_ended_today'])->toBe($after['visits_ended_today'])
        ->and($nextDay)->not->toHaveKey('visits_ended_today');
});

it('práce o dvou částech skončí až poslední částí', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $id = Appointments::id(Appointments::ok($a->hold($a->tradesman(), [Appointments::slot('2026-11-11 09:00', 120), Appointments::slot('2026-11-12 09:00', 120)], AppointmentKind::Work)));
    Appointments::ok($a->confirm($a->customer(), $id));

    $this->travelTo(Appointments::at('2026-11-11 12:00'));
    $afterFirst = Dossiers::of($a->company, CueSubject::ROOM, $room)['open_items'];
    $this->travelTo(Appointments::at('2026-11-12 11:10'));
    $afterLast = Dossiers::of($a->company, CueSubject::ROOM, $room)['open_items'];

    expect(array_column($afterFirst['appointments'], 'id'))->toBe([$id])
        ->and($afterFirst)->not->toHaveKey('visits_ended_today')
        ->and($afterLast)->not->toHaveKey('appointments')
        ->and($afterLast['visits_ended_today'])->toHaveCount(1)
        ->and($afterLast['visits_ended_today'][0])->toMatchArray(['id' => $id, 'kind' => 'work'])
        ->and($afterLast['visits_ended_today'][0]['parts'])->toHaveCount(2);
});

it('dnes je den firmy, ne den v UTC: návštěva do 23:30 je po půlnoci firmy včerejší', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $id = $a->agreed(Appointments::slot('2026-11-11 22:30'));

    $this->travelTo(Appointments::at('2026-11-11 23:40'));
    $sameDay = Dossiers::of($a->company, CueSubject::ROOM, $room)['open_items'];
    // 0:30 v Praze je 23:30 UTC téhož dne jako konec návštěvy.
    $this->travelTo(Appointments::at('2026-11-12 00:30'));
    $afterMidnight = Dossiers::of($a->company, CueSubject::ROOM, $room)['open_items'];

    expect(array_column($sameDay['visits_ended_today'], 'id'))->toBe([$id])
        ->and($afterMidnight)->not->toHaveKey('visits_ended_today');
});

it('zrušený termín mezi skončené návštěvy nepatří', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    Appointments::ok($a->cancel($a->customer(), $a->agreed(Appointments::slot('2026-11-11 09:00'))));

    $this->travelTo(Appointments::at('2026-11-11 10:10'));

    expect(Dossiers::of($a->company, CueSubject::ROOM, $room)['open_items'])->not->toHaveKey('visits_ended_today');
});

it('firma vidí jen své skončené návštěvy, i když má jiná firma téhož zákazníka ve stejný čas', function () {
    $a = Appointments::scene(Companies::create('Hájek podlahy'));
    $b = Appointments::scene(Companies::create('Novák střechy'));
    $ofA = $a->agreed(Appointments::slot('2026-11-11 09:00'));
    $ofB = $b->agreed(Appointments::slot('2026-11-11 09:00'));

    $this->travelTo(Appointments::at('2026-11-11 10:10'));
    $visits = fn (Appointments $scene) => array_column(
        Dossiers::of($scene->company, CueSubject::ROOM, Dossiers::room($scene->company, $scene->customerId))['open_items']['visits_ended_today'],
        'id',
    );

    expect($visits($a))->toBe([$ofA])->and($visits($b))->toBe([$ofB]);
});

it('deset minut po konci termínu se Hlídač z podnětu appointment.ended zeptá řemeslníka a zákazníkovi nic neodejde', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $id = $a->agreed(Appointments::slot('2026-11-11 09:00'));
    Turns::drainEvents();

    $this->travelTo(Appointments::at('2026-11-11 10:10'));
    Appointments::timers();
    Turns::drainEvents();
    $sentBefore = RecordingOutbound::$sent;
    $outboundBefore = Turns::outbound($a->company, $room);
    $model = FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Byl jsi u Novákové na zaměření. Jak to dopadlo?'], id: 'call_visit'),
        Reply::withText('Zeptala jsem se.'),
    ]);

    // Začátek tahu dává databáze, jejíž hodiny necestují: bez toho by složka tahu skládala skutečný dnešek.
    Turns::startAt(Appointments::at('2026-11-11 10:10'));
    Turns::run($a->company, $room, AssistantMode::Watcher);

    $taken = CompanyContext::run($a->company->id, fn () => AssistantCue::ofSubject(CueSubject::ROOM, $room)
        ->where('source_ref', DB::table('domain_events')->where('type', 'appointment.ended')->where('aggregate_id', $id)->value('id'))->sole());
    $questions = CompanyContext::run($a->company->id, fn () => Proposal::query()->where('type', 'question')->where('subject_id', $room)->get()
        ->filter(fn (Proposal $card) => ($card->payload['text'] ?? null) === 'Byl jsi u Novákové na zaměření. Jak to dopadlo?')->values()->all());
    expect($a->events('appointment.ended'))->toHaveCount(1)
        ->and($taken->status)->toBe(CueStatus::Thought)
        ->and($model->prompts()[0]->system)->toContain('"visits_ended_today":[{"id":"'.$id.'"')
        ->and($questions)->toHaveCount(1)
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(AskForDecisionTool::ASKED)
        ->and(RecordingOutbound::$sent)->toBe($sentBefore)
        ->and(Turns::outbound($a->company, $room))->toBe($outboundBefore);
});
