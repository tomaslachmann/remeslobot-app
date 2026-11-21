<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\WakeSubject\WakeSubjectTool;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Porada ráno a večer nad firmou (#263, ADR 0044), šev 3 s fake modelem nad podnětem `clock` nad firmou:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | ranní podnět `clock` nad firmou, model pošle `notify_tradesman` | oznámení je kartou v rozhovoru vlastníka, tah zapíše `acted`, zákazníkovi nic neodejde |
 * | model v poradě zavolá `wake_subject` na místnost | vznikne podnět `event` `briefing:{turn_id}:{room}` a probudí se tah nad místností; podruhé nic |
 * | `wake_subject` na neexistující místnost nebo cizí ID | chyba nástroje, žádný podnět |
 * | podnět sloučený do porady, i přes dva kroky `merged_into` | model ho dostane před podnětem porady s `merged_from` |
 * | složka firmy | otevřené zakázky od nejstarší s posledním rozhodnutím, dnešní a zítřejší termíny, včerejší mlčení a `revisit` |
 * | firma bez zakázek (první porada) | ve složce nic otevřeného a žádné rozhodnutí |
 * | složka firmy A vedle firmy B | zakázky a termíny firmy B ve složce A nejsou |
 *
 * „Teď“ je pondělí 9. 11. 2026 7:30, jen složka je počítaná v 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 07:30'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

afterEach(fn () => Turns::repairInserts());

/** Ranní porada firmy: podnět `clock`, jak ho zakládá plánovač; vrátí jeho ID. */
function morningBriefing(Company $company): string
{
    $record = CompanyContext::run($company->id, fn () => app(Briefings::class)->forToday(now()->toImmutable())[0]);

    return (string) CompanyActions::run($company, $record)->data['cue_id'];
}

/** Jeden běh porady nad firmou, jak ho pustí job. */
function runBriefing(Company $company): void
{
    app(AssistantTurns::class)->run($company->id, CueSubject::COMPANY, $company->id, AssistantMode::Watcher);
}

/** Rozhodnutí myslícího tahu zapsané mimo aplikaci (pod vlastníkem schématu). */
function seedDecision(Company $company, string $subjectType, string $subjectId, string $kind, string $localDate): void
{
    DB::connection(Connections::OWNER)->table('assistant_decisions')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'turn_id' => (string) Str::uuid7(), 'subject_type' => $subjectType,
        'subject_id' => $subjectId, 'kind' => $kind, 'reason' => 'waiting_for_customer', 'note' => null,
        'revisit_at' => $kind === 'revisit' ? '2026-11-10 09:00:00+01' : null,
        'local_date' => $localDate,
    ]);
}

/** @return list<Proposal> */
function briefingCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->orderBy('created_at')->get()->all());
}

it('ranní porada pošle přehled oznámením do rozhovoru vlastníka, tah rozhodl a zákazníkovi nic neodejde', function () {
    $a = Appointments::scene();
    morningBriefing($a->company);
    $model = FakeModel::swap([Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Dnes nic nehoří.'], id: 'call_overview'), Reply::withText('Hotovo.')]);

    runBriefing($a->company);

    [$card] = briefingCards($a->company);
    $decisions = CompanyContext::run($a->company->id, fn () => AssistantDecision::query()->get()->all());
    $envelope = json_decode(Turns::inputsOf($model->prompts()[0]), true)[0];
    expect($card->type)->toBe('notice')
        ->and([$card->subject_type, $card->subject_id])->toBe(['conversation', $a->workerId])
        ->and($card->payload)->toBe(['text' => 'Dnes nic nehoří.'])
        ->and($envelope)->toMatchArray(['source' => 'cue', 'kind' => 'clock', 'source_ref' => 'briefing:morning:2026-11-09'])
        ->and($model->prompts()[0]->system)->toContain('Složka: co víš')->toContain('"company_name":"Hájek podlahy"')
        ->and($decisions)->toHaveCount(1)
        ->and([$decisions[0]->kind, $decisions[0]->subject_type, $decisions[0]->proposal_id])->toBe([DecisionKind::Acted, 'company', $card->id])
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(NotifyTradesmanTool::NOTIFIED)
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('wake_subject na člověka založí podnět event se zdrojem briefing:{tah}:{místnost} a probudí tah nad ním, podruhé nic', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    morningBriefing($a->company);
    $model = FakeModel::swap([
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'room', 'subject_id' => $room], id: 'call_wake'),
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'room', 'subject_id' => $room], id: 'call_again'),
        ReplyTurns::silent(),
    ]);

    runBriefing($a->company);

    [$turn] = Turns::all($a->company);
    $cues = CompanyContext::run($a->company->id, fn () => AssistantCue::ofSubject('room', $room)->get()->all());
    expect($cues)->toHaveCount(1)
        ->and([$cues[0]->kind, $cues[0]->source_ref])->toBe([CueKind::Event, "briefing:{$turn->id}:{$room}"])
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(WakeSubjectTool::WOKEN)
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(WakeSubjectTool::ALREADY)
        ->and(briefingCards($a->company))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'room' && $job->subjectId === $room);
});

it('wake_subject na neexistující místnost nebo zakázku jiné firmy: chyba nástroje a žádný podnět', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(Companies::create('Novák střechy'));
    morningBriefing($a->company);
    $model = FakeModel::swap([
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'room', 'subject_id' => (string) Str::uuid7()], id: 'call_missing'),
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'job', 'subject_id' => $b->jobId], id: 'call_foreign'),
        ReplyTurns::silent(),
    ]);

    runBriefing($a->company);

    $cues = CompanyContext::run($a->company->id, fn () => AssistantCue::query()->where('kind', CueKind::Event)->get()->all());
    expect(ReplyTurns::results($model)[0][0])->toStartWith(WakeSubjectTool::NOT_FOUND)
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(WakeSubjectTool::NOT_FOUND)
        ->and(array_column(ReplyTurns::results($model), 1))->toBe([true, true])
        ->and($cues)->toBe([]);
});

it('podnět sloučený do porady, i přes dva kroky merged_into, dostane model před podnětem porady s merged_from', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $briefing = morningBriefing($a->company);
    $sunk = fn (string $subjectType, string $subjectId) => (string) CompanyActions::run($a->company, new RecordCue($subjectType, $subjectId, CueKind::Event, (string) Str::uuid7(), now()->subMinutes(5)->toIso8601ZuluString('microsecond'), '2026-11-09'))->data['cue_id'];
    $evening = $sunk('company', $a->company->id);
    $event = $sunk('room', $room);
    // Sloučení dělají stráže (#533); tady je odkaz zapsaný přímo: událost do večerní porady, ta do ranní.
    DB::connection(Connections::OWNER)->table('assistant_cues')->where('id', $evening)->update(['status' => 'merged', 'merged_into' => $briefing]);
    DB::connection(Connections::OWNER)->table('assistant_cues')->where('id', $event)->update(['status' => 'merged', 'merged_into' => $evening]);
    $model = FakeModel::swap([ReplyTurns::silent()]);

    runBriefing($a->company);

    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true);
    expect(array_column($inputs, 'kind'))->toBe(['event', 'event', 'clock'])
        ->and($inputs[0]['merged_from'])->toBe(['subject_type' => 'company', 'subject_id' => $a->company->id])
        ->and($inputs[1]['merged_from'])->toBe(['subject_type' => 'room', 'subject_id' => $room])
        ->and($inputs[2])->not->toHaveKey('merged_from');
});

it('složka firmy: otevřené zakázky od nejstarší s posledním rozhodnutím, dnešní a zítřejší termíny, včerejší mlčení', function () {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    $a->held($a->tradesman(), Appointments::slot('2026-11-09 13:00'));
    $a->held($a->tradesman(), Appointments::slot('2026-11-10 09:00'));
    $a->held($a->tradesman(), Appointments::slot('2026-11-12 09:00'));
    seedDecision($a->company, 'job', $a->jobId, 'silent', '2026-11-09');
    seedDecision($a->company, 'job', $a->jobId, 'revisit', '2026-11-09');
    seedDecision($a->company, 'room', Dossiers::room($a->company, $b->customerId), 'silent', '2026-11-08');
    seedDecision($a->company, 'job', $b->jobId, 'acted', '2026-11-08');

    $dossier = Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id, at: Appointments::at('2026-11-09 10:00'));

    expect($dossier['who'])->toBe(['company_name' => 'Hájek podlahy', 'open_jobs' => 2])
        ->and(array_column($dossier['open_items']['open_jobs'], 'job_id'))->toBe([$a->jobId, $b->jobId])
        ->and($dossier['open_items']['open_jobs'][0]['last_decision']['kind'])->toBe('revisit')
        ->and($dossier['open_items']['open_jobs'][1]['last_decision']['kind'])->toBe('acted')
        ->and($dossier['open_items']['open_jobs'][0])->not->toHaveKey('last_step')
        ->and($dossier['open_items']['appointments_today_and_tomorrow'])->toHaveCount(2)
        ->and(array_column($dossier['open_items']['appointments_today_and_tomorrow'], 'job_id'))->toBe([$a->jobId, $a->jobId])
        ->and($dossier['open_items']['yesterday_decisions'])->toHaveCount(1)
        ->and($dossier['open_items']['yesterday_decisions'][0])->toMatchArray(['subject_type' => 'room', 'kind' => 'silent', 'reason' => 'waiting_for_customer']);
});

it('první porada: firma bez zakázek má ve složce nic otevřeného a žádné rozhodnutí', function () {
    $company = Companies::create('Hájek podlahy');

    $dossier = Dossiers::of($company, CueSubject::COMPANY, $company->id);

    expect($dossier['who'])->toBe(['company_name' => 'Hájek podlahy', 'open_jobs' => 0])
        ->and($dossier['open_items'])->toBe([])
        ->and($dossier['what_you_decided'])->toBe([]);
});

it('složka firmy A nenese zakázky ani termíny firmy B', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(Companies::create('Novák střechy'));
    $b->held($b->tradesman(), Appointments::slot('2026-11-09 13:00'));

    $dossier = Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id);

    expect(array_column($dossier['open_items']['open_jobs'], 'job_id'))->toBe([$a->jobId])
        ->and($dossier['open_items'])->not->toHaveKey('appointments_today_and_tomorrow')
        ->and(json_encode($dossier, JSON_THROW_ON_ERROR))->not->toContain($b->jobId);
});
