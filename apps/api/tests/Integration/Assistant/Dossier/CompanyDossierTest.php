<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Context\Dossier\OpenItems\Company\CompanyAppointmentItems;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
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
use Tests\Support\CompanySpends;
use Tests\Support\Jobs;
use Tests\Support\Proposals;

/*
 * Složka firmy pro poradu (#263, ADR 0044), šev 3: co porada čte.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | firma se dvěma otevřenými zakázkami | řádky od nejstarší s fakty zakázky, zákazníkem, `room_id`, posledním krokem a rozhodnutím z tahů nad zakázkou i místností |
 * | uzavřená zakázka | do `who.open_jobs` ani do řádků nepatří |
 * | termíny dnes, zítra, pozítří a za tři dny | ve složce jen dnešní a zítřejší, každý se zakázkou, zákazníkem a místem |
 * | víc než 20 zakázek | ve složce nejstarších 20, počet všech v `who`, termín nejnovější zakázky nese její řádek |
 * | zakázka s adresou a čekající na kontrolu | řádek nese `place` a `under_review` |
 * | stav útraty firmy | `below`, `soft`, `hard` |
 * | rozhodnutí před a po poslední poradě | ve složce jen mlčení a „podívám se znovu“ po ní, ne z porady samé |
 * | první porada (žádné rozhodnutí porady) | rozhodnutí za posledních 24 hodin |
 * | složka člověka a zakázky | firemní části nemá |
 * | složka firmy A vedle firmy B | zakázky a termíny firmy B ve složce A nejsou |
 * | podnět sloučený do porady přes dva kroky | model ho dostane od nejstaršího a s `merged_from` |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

/** Rozhodnutí myslícího tahu zapsané mimo aplikaci (pod vlastníkem schématu) s časem vzniku. */
function seedDecision(string $companyId, string $subjectType, string $subjectId, string $kind, string $createdAt): void
{
    DB::connection(Connections::OWNER)->table('assistant_decisions')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $companyId, 'turn_id' => (string) Str::uuid7(), 'subject_type' => $subjectType,
        'subject_id' => $subjectId, 'kind' => $kind, 'reason' => 'waiting_for_customer', 'note' => null,
        'revisit_at' => $kind === 'revisit' ? '2026-11-10 09:00:00+01' : null,
        'local_date' => '2026-11-09', 'created_at' => $createdAt,
    ]);
}

it('otevřené zakázky od nejstarší s fakty, zákazníkem a posledním pohybem z tahů nad zakázkou i místností', function () {
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    $closed = Jobs::create($a->company, $a->customerId, 'Uzavřená');
    CompanyActions::run($a->company, new OverrideJobStatus($closed, JobStatus::Lost, Jobs::load($a->company, $closed)->version, CloseReason::CustomerRejected));
    $room = Dossiers::room($a->company, $a->customerId);
    $roomTurn = Turns::finished($a->company, AssistantMode::Watcher, $room);
    app(Steps::class)->record(Actor::system($a->company->id), new RecordStep(StepKind::Discarded, result: ['tool' => 'create_appointment'], turnId: $roomTurn), 'test:room-step');
    seedDecision($a->company->id, 'job', $a->jobId, 'silent', '2026-11-09 08:00:00+01');
    seedDecision($a->company->id, 'room', $room, 'revisit', '2026-11-09 09:00:00+01');
    seedDecision($a->company->id, 'job', $b->jobId, 'silent', '2026-11-09 08:30:00+01');

    $dossier = Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id);
    [$first, $second] = $dossier['open_items']['open_jobs'];

    expect($dossier['who'])->toMatchArray(['company_name' => 'Hájek podlahy', 'open_jobs' => 2, 'spending_cap' => 'below'])
        ->and([$first['id'], $second['id']])->toBe([$a->jobId, $b->jobId])
        ->and($first)->toMatchArray(['title' => 'Koupelna Nováková', 'has_address' => false, 'room_id' => $room])
        ->and($first['last_step']['kind'])->toBe('discarded')
        ->and($first['last_decision']['kind'])->toBe('revisit')
        ->and($second['last_decision']['kind'])->toBe('silent')
        ->and($second)->not->toHaveKey('last_step');
});

it('termíny dnes a zítra nesou zakázku se zákazníkem a místem, ne termín pozítří, za tři dny a ne zrušený', function () {
    $a = Appointments::scene();
    $today = $a->held($a->tradesman(), Appointments::slot('2026-11-09 13:00'));
    $tomorrow = $a->held($a->tradesman(), Appointments::slot('2026-11-10 09:00'));
    $a->held($a->tradesman(), Appointments::slot('2026-11-12 09:00'));
    $a->held($a->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $cancelled = $a->held($a->tradesman(), Appointments::slot('2026-11-09 15:00'));
    Appointments::ok($a->release($a->tradesman(), $cancelled));

    $items = Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id)['open_items']['appointments_today_and_tomorrow'];

    expect(array_column($items, 'id'))->toBe([$today, $tomorrow])
        ->and($items[0]['job_details'])->toMatchArray(['id' => $a->jobId, 'title' => 'Koupelna Nováková', 'has_address' => false]);
});

it('rozhodnutí od poslední porady: jen mlčení a revisit po ní, ne z porady samé; první porada bere 24 hodin', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    seedDecision($a->company->id, 'room', $room, 'silent', '2026-11-08 20:00:00+01');
    seedDecision($a->company->id, 'job', $a->jobId, 'silent', '2026-11-06 09:00:00+01');
    // 32 hodin před poradou: první porada bere jen posledních 24.
    seedDecision($a->company->id, 'job', $a->jobId, 'silent', '2026-11-08 02:00:00+01');
    $first = Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id)['open_items']['decisions_since_last_briefing'];
    $firstKinds = array_column($first, 'subject_id');

    // Dvě porady: rozhoduje poslední, mlčení mezi nimi (včera 20:00) už neplatí.
    seedDecision($a->company->id, 'company', $a->company->id, 'silent', '2026-11-08 18:00:00+01');
    seedDecision($a->company->id, 'company', $a->company->id, 'silent', '2026-11-09 07:00:00+01');
    // Ve stejném okamžiku jako porada už je po ní, ne od ní; po „teď“ (10:00) ještě není.
    seedDecision($a->company->id, 'room', $room, 'silent', '2026-11-09 07:00:00+01');
    seedDecision($a->company->id, 'room', $room, 'silent', '2026-11-09 10:30:00+01');
    seedDecision($a->company->id, 'job', $a->jobId, 'acted', '2026-11-09 08:00:00+01');
    seedDecision($a->company->id, 'room', $room, 'revisit', '2026-11-09 09:00:00+01');
    $after = Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id)['open_items']['decisions_since_last_briefing'];

    expect($firstKinds)->toBe([$room])
        ->and(array_column($after, 'kind'))->toBe(['revisit'])
        ->and($after[0])->toMatchArray(['subject_type' => 'room', 'subject_id' => $room, 'reason' => 'waiting_for_customer', 'look_again_at' => '2026-11-10T09:00:00+01:00']);
});

it('první porada: firma bez zakázek má ve složce nic otevřeného a žádné rozhodnutí', function () {
    $company = Companies::create('Hájek podlahy');

    $dossier = Dossiers::of($company, CueSubject::COMPANY, $company->id);

    expect($dossier['who'])->toBe([
        'company_name' => 'Hájek podlahy', 'open_jobs' => 0, 'spending_cap' => 'below',
        'known_so_far' => ['company_details' => null, 'ico' => false, 'price_list_items' => 0, 'people' => 0, 'registry_entry' => false, 'bank_accounts' => 0, 'default_bank_account' => false, 'price_list_vat_mismatch' => 0, 'price_basis' => null, 'assistant_pair' => false, 'working_hours' => false, 'free_agreements' => 0, 'template_agreements' => false],
    ])
        ->and($dossier['open_items'])->toBe([])
        ->and($dossier['what_you_decided'])->toBe([]);
});

it('složka člověka a zakázky firemní části nemá', function () {
    $a = Appointments::scene();
    $a->held($a->tradesman(), Appointments::slot('2026-11-09 13:00'));

    seedDecision($a->company->id, 'room', Dossiers::room($a->company, $a->customerId), 'silent', '2026-11-09 08:00:00+01');
    $room = Dossiers::of($a->company, CueSubject::ROOM, Dossiers::room($a->company, $a->customerId))['open_items'];
    $job = Dossiers::of($a->company, CueSubject::JOB, $a->jobId)['open_items'];

    expect($room)->not->toHaveKeys(['open_jobs', 'appointments_today_and_tomorrow', 'decisions_since_last_briefing'])
        ->and($job)->not->toHaveKeys(['open_jobs', 'appointments_today_and_tomorrow', 'decisions_since_last_briefing']);
});

it('složka firmy A nenese zakázky ani termíny firmy B', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(Companies::create('Novák střechy'));
    $b->held($b->tradesman(), Appointments::slot('2026-11-09 13:00'));

    $dossier = Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id);

    expect(array_column($dossier['open_items']['open_jobs'], 'id'))->toBe([$a->jobId])
        ->and($dossier['open_items'])->not->toHaveKey('appointments_today_and_tomorrow')
        ->and(json_encode($dossier, JSON_THROW_ON_ERROR))->not->toContain($b->jobId);
});

it('podnět sloučený do porady přes dva kroky dostane model od nejstaršího a s merged_from', function () {
    Queue::fake([RunAssistantTurn::class]);
    $this->travelTo(Appointments::at('2026-11-09 07:30'));
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $record = CompanyContext::run($a->company->id, fn () => app(Briefings::class)->upcoming(now()->toImmutable()));
    $briefing = (string) CompanyActions::run($a->company, $record)->data['cue_id'];
    $sunk = fn (string $type, string $id, int $minutes) => (string) CompanyActions::run($a->company, new RecordCue($type, $id, CueKind::Event, (string) Str::uuid7(), now()->subMinutes($minutes)->toIso8601ZuluString('microsecond'), '2026-11-09'))->data['cue_id'];
    $evening = $sunk('company', $a->company->id, 5);
    $event = $sunk('room', $room, 10);
    // Sloučení dělají stráže (#533); tady je odkaz zapsaný přímo: událost do večerní porady, ta do ranní.
    DB::connection(Connections::OWNER)->table('assistant_cues')->where('id', $evening)->update(['status' => 'merged', 'merged_into' => $briefing]);
    DB::connection(Connections::OWNER)->table('assistant_cues')->where('id', $event)->update(['status' => 'merged', 'merged_into' => $evening]);
    $model = FakeModel::swap([ReplyTurns::silent()]);

    app(AssistantTurns::class)->run($a->company->id, CueSubject::COMPANY, $a->company->id, AssistantMode::Watcher);

    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true);
    expect(array_column($inputs, 'kind'))->toBe(['event', 'event', 'clock'])
        ->and($inputs[0]['merged_from'])->toBe(['subject_type' => 'room', 'subject_id' => $room])
        ->and($inputs[1]['merged_from'])->toBe(['subject_type' => 'company', 'subject_id' => $a->company->id])
        ->and($inputs[2])->not->toHaveKey('merged_from')
        ->and(CompanyContext::run($a->company->id, fn () => AssistantCue::query()->where('status', 'thought')->count()))->toBe(1);
});

it('zakázka s adresou a čekající na kontrolu nese místo a under_review', function () {
    $a = Appointments::scene();
    $withSite = Jobs::create($a->company, $a->customerId, 'Střecha', 'Dlouhá 1, Praha');
    $room = Dossiers::room($a->company, $a->customerId);
    Proposals::send($a->company, new RaiseProposal('notice', 'room', $room, ['text' => 'Zakázka ke kontrole.'], JobsUnderReview::key($withSite), about: About::noArea()->waiting()));

    $rows = array_column(Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id)['open_items']['open_jobs'], null, 'id');

    expect($rows[$withSite])->toMatchArray(['place' => 'Dlouhá 1, Praha', 'has_address' => true, 'under_review' => true])
        ->and($rows[$a->jobId])->not->toHaveKeys(['place', 'under_review']);
});

it('víc než 20 zakázek: ve složce nejstarších 20, počet všech v who, termín nejnovější zakázky nese její řádek', function () {
    $a = Appointments::scene();
    $newest = '';
    foreach (range(1, 21) as $n) {
        $newest = Jobs::create($a->company, $a->customerId, "Zakázka {$n}");
    }
    (new Appointments($a->company, $a->workerId, $a->customerId, $newest))->held($a->tradesman(), Appointments::slot('2026-11-09 13:00'));

    $dossier = Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id);

    expect($dossier['who']['open_jobs'])->toBe(22)
        ->and($dossier['open_items']['open_jobs'])->toHaveCount(20)
        ->and(array_column($dossier['open_items']['open_jobs'], 'id'))->not->toContain($newest)
        ->and($dossier['open_items']['appointments_today_and_tomorrow'][0]['job_details'])->toMatchArray(['id' => $newest, 'title' => 'Zakázka 21']);
});

it('stav útraty vůči stropům firmy: pod, měkký, tvrdý', function (?int $crowns, string $state) {
    $company = Companies::create('Hájek podlahy');
    if ($crowns !== null) {
        CompanySpends::spentToday($company, $crowns);
    }

    expect(Dossiers::of($company, CueSubject::COMPANY, $company->id)['who']['spending_cap'])->toBe($state);
})->with([[null, 'below'], [150, 'soft'], [300, 'hard']]);

it('zítřek se počítá podle pásma firmy, ne podle UTC: o půl jedné v noci je zítřejší termín ve složce', function () {
    $a = Appointments::scene();
    $tomorrow = $a->held($a->tradesman(), Appointments::slot('2026-11-10 09:00'));

    $items = Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id, at: Appointments::at('2026-11-09 00:30'))['open_items']['appointments_today_and_tomorrow'];

    expect(array_column($items, 'id'))->toBe([$tomorrow]);
});

it('termíny ve složce nejsou nad limit: při limitu 2 jsou dva nejbližší', function () {
    $a = Appointments::scene();
    $first = $a->held($a->tradesman(), Appointments::slot('2026-11-09 13:00'));
    $second = $a->held($a->tradesman(), Appointments::slot('2026-11-09 14:00'));
    $a->held($a->tradesman(), Appointments::slot('2026-11-10 09:00'));

    $items = CompanyContext::run($a->company->id, fn () => app(CompanyAppointmentItems::class)->of(['company_wide' => true], now()->toImmutable(), 2));

    expect(array_column($items, 'id'))->toBe([$first, $second]);
});
