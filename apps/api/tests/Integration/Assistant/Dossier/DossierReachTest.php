<?php

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Kam složka (#225) sahá: přes spojené místnosti (anonymní místnost přiřazená člověku), přes
 * návrhy k subjektu, přesně 14 dní zpátky i pro čas v jiném pásmu a u zakázky jen její termíny; termín jiného
 * zákazníka jen jako druhý termín srážky, kterou určila stráž (#352): nabídka řemeslníka podržená odkazem srážkou
 * není, podržení parťáka s povolením přes nabídku ano a obě strany ho vidí, domluvený termín ani termín posunutý
 * mimo sporný čas srážku nemají. U tří podržení na jeden čas jmenuje událost jen první překrytý termín (známá mez).
 */

uses(CleanDatabase::class);

/** Krok deníku k tahu nebo k návrhu; `$at` ho posune v čase. */
function dossierStep(Company $company, string $reason, ?string $turnId = null, ?string $proposalId = null, ?CarbonImmutable $at = null): void
{
    $key = 'test:'.Str::uuid7();
    app(Steps::class)->record(Actor::system($company->id), new RecordStep(StepKind::Discarded, $proposalId, result: ['tool' => 'create_appointment', 'reason' => $reason], turnId: $turnId), $key);
    if ($at !== null) {
        DB::connection(Connections::OWNER)->table('assistant_steps')->where('result->reason', $reason)->update(['created_at' => $at->format('Y-m-d H:i:s.uP')]);
    }
}

/** Rozhodnutí myšlení o místnosti `$room`, volitelně v čase `$at`. */
function dossierDecision(Company $company, string $room, string $note, ?CarbonImmutable $at = null): void
{
    DB::connection(Connections::OWNER)->table('assistant_decisions')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'turn_id' => (string) Str::uuid7(), 'subject_type' => CueSubject::ROOM,
        'subject_id' => $room, 'kind' => 'silent', 'reason' => 'waiting_for_customer', 'note' => $note,
        'local_date' => ($at ?? CarbonImmutable::now())->toDateString(), ...($at === null ? [] : ['created_at' => $at->format('Y-m-d H:i:s.uP')]),
    ]);
}

it('po přiřazení anonymní místnosti člověku vidí jeho složka i kroky, rozhodnutí a návrhy z ní', function () {
    $company = Companies::create('Hájek podlahy');
    $person = People::create($company, 'Jana', '+420731000111');
    $jana = (string) Rooms::sms($company, '+420731000111', 'Zpráva Jany.')->roomId;
    $anonymous = (string) Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'První dotaz z neznámého čísla.', conversationKey: 'petr'))->roomId;
    dossierStep($company, 'from_anonymous_turn', Turns::finished($company, AssistantMode::Watcher, $anonymous));
    dossierStep($company, 'from_anonymous_proposal', proposalId: Proposals::id(Proposals::raise($company, 'notice', ['text' => 'Ptá se na cenu.'], $anonymous)));
    dossierDecision($company, $anonymous, 'Rozhodnuto ještě v anonymní místnosti.');
    expect(Dossiers::of($company, CueSubject::ROOM, $jana)['what_you_decided'])->toBe([]);

    expect(CompanyActions::run($company, new AssignRoom($anonymous, $person))->ok())->toBeTrue();
    $dossier = Dossiers::of($company, CueSubject::ROOM, $jana);

    expect(array_column($dossier['what_you_did'], 'reason'))->toBe(['from_anonymous_turn', 'from_anonymous_proposal'])
        ->and(array_column($dossier['what_you_decided'], 'note'))->toBe(['Rozhodnuto ještě v anonymní místnosti.'])
        ->and(array_column($dossier['open_items']['waiting_for_tradesman'], 'text'))->toBe(['Ptá se na cenu.']);
});

it('krok k návrhu subjektu je ve složce i bez tahu, krok k cizímu návrhu ne', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $other = Dossiers::room($a->company, $a->otherCustomer()->customerId);
    dossierStep($a->company, 'own_proposal', proposalId: Proposals::id(Proposals::raise($a->company, 'notice', ['text' => 'Chce fakturu.'], $room)));
    dossierStep($a->company, 'foreign_proposal', proposalId: Proposals::id(Proposals::raise($a->company, 'notice', ['text' => 'Jiný zákazník.'], $other)));

    expect(array_column(Dossiers::of($a->company, CueSubject::ROOM, $room)['what_you_did'], 'reason'))->toBe(['own_proposal']);
});

it('okno 14 dní platí přesně i pro tah začatý v pásmu firmy: zprávy, kroky i rozhodnutí', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $startedAt = CarbonImmutable::now('Europe/Prague');
    $edge = $startedAt->utc()->subDays(Dossier::DAYS);
    $turn = Turns::finished($a->company, AssistantMode::Watcher, $room);
    foreach (['inside' => $edge->addMinutes(30), 'outside' => $edge->subMinutes(30)] as $side => $at) {
        $message = (string) Rooms::sms($a->company, '777123456', "Zpráva {$side}")->messageId;
        Dossiers::patchMessage($message, ['created_at' => $at->format('Y-m-d H:i:s.uP')]);
        dossierStep($a->company, "step_{$side}", $turn, at: $at);
        dossierDecision($a->company, $room, "Rozhodnutí {$side}", $at);
    }

    $dossier = Dossiers::of($a->company, CueSubject::ROOM, $room, $startedAt);

    expect(array_column($dossier['recent_messages'], 'body'))->toContain('Zpráva inside')->not->toContain('Zpráva outside')
        ->and(array_column($dossier['what_you_did'], 'reason'))->toBe(['step_inside'])
        ->and(array_column($dossier['what_you_decided'], 'note'))->toBe(['Rozhodnutí inside']);
});

it('zakázka: otevřené termíny jen té zakázky', function () {
    $this->travelTo(Appointments::at('2026-11-09 08:00'));
    $a = Appointments::scene();
    $other = $a->otherCustomer();
    $own = $a->agreed(Appointments::slot('2026-11-11 09:00'));
    $foreign = $other->agreed(Appointments::slot('2026-11-12 09:00'));

    $open = Dossiers::of($a->company, CueSubject::JOB, $a->jobId)['open_items'];

    expect(array_column($open['appointments'], 'id'))->toBe([$own])
        ->and(json_encode($open, JSON_THROW_ON_ERROR))->not->toContain($foreign);
});

it('srážka: čekající termín ukáže druhý termín srážky i s jeho zakázkou, jiné termíny druhého zákazníka ne', function () {
    $this->travelTo(Appointments::at('2026-11-09 08:00'));
    $a = Appointments::scene();
    $other = $a->otherCustomer();
    $a->held($a->customer(), Appointments::slot('2026-11-11 09:00'));
    $theirs = $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));
    $elsewhere = $other->held($other->customer(), Appointments::slot('2026-11-12 09:00'));
    $agreed = $a->agreed(Appointments::slot('2026-11-13 09:00'));

    $open = Dossiers::of($a->company, CueSubject::JOB, $a->jobId)['open_items'];

    expect($open['appointments'][0]['collides_with'])->toHaveCount(1)
        ->and($open['appointments'][0]['collides_with'][0])->toMatchArray(['id' => $theirs, 'state' => 'awaiting_tradesman', 'job_id' => $other->jobId])
        ->and($open['appointments'][1])->toMatchArray(['id' => $agreed])->not->toHaveKey('collides_with')
        ->and(json_encode($open, JSON_THROW_ON_ERROR))->not->toContain($elsewhere);
});

/** Parťák s povolením oblasti podržet termín zákazníkovi scény (strop, jaký by dala brána). */
function dossierGrantedAssistant(Appointments $scene): Actor
{
    GrantedAreas::install(true);

    return GateCeiling::under($scene->assistant(), HoldAppointment::class, $scene->customerId);
}

/** Položky termínů ve složce zakázky scény podle ID. */
function dossierAppointments(Appointments $scene): array
{
    return array_column(Dossiers::of($scene->company, CueSubject::JOB, $scene->jobId)['open_items']['appointments'] ?? [], null, 'id');
}

it('srážka je jen to, co určila stráž (#352, review #1325 S1): nabídku řemeslníka podrženou odkazem ani jedna složka nenese', function () {
    $this->travelTo(Appointments::at('2026-11-09 08:00'));
    $a = Appointments::scene();
    $other = $a->otherCustomer();
    $offer = $a->held($a->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $hold = $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));

    expect(dossierAppointments($a)[$offer])->not->toHaveKey('collides_with')
        ->and(dossierAppointments($other)[$hold])->not->toHaveKey('collides_with');
});

it('srážka z podržení parťáka s povolením přes nabídku: nabídka v místnosti A nese podržení B (strana nabídky)', function () {
    $this->travelTo(Appointments::at('2026-11-09 08:00'));
    $a = Appointments::scene();
    $other = $a->otherCustomer();
    $offer = $a->held($a->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $hold = $other->held(dossierGrantedAssistant($other), Appointments::slot('2026-11-11 09:00'));

    expect($other->load($hold)->state->value)->toBe('awaiting_tradesman')
        ->and(dossierAppointments($a)[$offer]['collides_with'][0])->toMatchArray(['id' => $hold, 'job_id' => $other->jobId])
        ->and(dossierAppointments($other)[$hold]['collides_with'][0])->toMatchArray(['id' => $offer, 'job_id' => $a->jobId]);
});

it('domluvený termín collides_with nemá, ani když jeho čas dál drží nabídka jinému zákazníkovi ze srážky', function () {
    $this->travelTo(Appointments::at('2026-11-09 08:00'));
    $a = Appointments::scene();
    $other = $a->otherCustomer();
    $hold = $a->held($a->customer(), Appointments::slot('2026-11-11 09:00'));
    // Řemeslník nabídne druhému zákazníkovi čas přes podržení A (srážka v události), pak A potvrdí.
    $offer = $other->held($other->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($a->confirm($a->tradesman(), $hold));

    expect($a->load($hold)->state->value)->toBe('agreed')
        ->and($other->load($offer)->state->value)->toBe('awaiting_customer')
        ->and(dossierAppointments($a)[$hold])->not->toHaveKey('collides_with')
        ->and(dossierAppointments($other)[$offer])->not->toHaveKey('collides_with');
});

it('termín srážky, který se po události posune mimo sporný čas, ve složce srážku nemá', function () {
    $this->travelTo(Appointments::at('2026-11-09 08:00'));
    $a = Appointments::scene();
    $other = $a->otherCustomer();
    $first = $a->held($a->customer(), Appointments::slot('2026-11-11 09:00'));
    $second = $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));
    expect(dossierAppointments($other)[$second]['collides_with'][0]['id'])->toBe($first);

    // Událost druhého podržení pořád jmenuje první, to se ale posunulo na čtvrtek: srážka už není.
    Appointments::ok($a->propose($a->tradesman(), $first, Appointments::slot('2026-11-12 09:00')));

    expect(dossierAppointments($other)[$second])->not->toHaveKey('collides_with')
        ->and(dossierAppointments($a)[$first])->not->toHaveKey('collides_with');
});

it('tři podržení na jeden čas: událost jmenuje jen první překrytý termín, po jeho konci zbylá dvojice collides_with nemá', function () {
    $this->travelTo(Appointments::at('2026-11-09 08:00'));
    $a = Appointments::scene();
    $b = $a->otherCustomer();
    $c = $a->otherCustomer('603333444');
    $first = $a->held($a->customer(), Appointments::slot('2026-11-11 09:00'));
    $second = $b->held($b->customer(), Appointments::slot('2026-11-11 09:00'));
    $third = $c->held($c->customer(), Appointments::slot('2026-11-11 09:00'));
    expect(array_column(dossierAppointments($c)[$third]['collides_with'], 'id'))->toBe([$first]);

    Appointments::ok($a->decline($a->tradesman(), $first));

    // Známá mez (review #1325 kolo 2, L1): B a C se kryjí, ale ani jedna událost nejmenuje druhého.
    expect(dossierAppointments($b)[$second])->not->toHaveKey('collides_with')
        ->and(dossierAppointments($c)[$third])->not->toHaveKey('collides_with');
});
