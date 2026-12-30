<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Gate\CustomerScope\CustomerScopeStep;
use App\Domain\Assistant\Modes\Customer\CustomerMode;
use App\Domain\Assistant\Tools\AgreedTime\Move\MoveAgreedTimeTool;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\EnquiryOfTurn\EnquiryOfTurn;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\HoldAppointment\HoldAppointmentTool;
use App\Domain\Assistant\Tools\HoldAppointment\HoldScene;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Nástroj podržení termínu `hold_appointment` v rozhovoru se zákazníkem (#345, rozhodnutí manažera
 * G1, G2 a G5). Bez povolení oblasti se čas podrží hned jako termín čekající na řemeslníka a ten
 * dostane jedinou otázku; s povolením je termín rovnou domluvený a řemeslník dostane zprávu složenou
 * ze stavu termínu. Nepatří-li žádost k otevřené zakázce, vznikne poptávka zákazníka tahu.
 * Srážky jsou v `HoldAppointmentCollisionTest`, obnovený tah a souběh v `HoldAppointmentReplayTest`.
 * „Teď“ je pondělí 9. 11. 2026 10:00: čas z kalendáře nejdřív úterý 0:00, lhůta na potvrzení nejpozději úterý 12:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => HoldTurns::repair());

it('bez povolení oblasti se čas podrží hned, čeká na řemeslníka do lhůty a řemeslník dostane jedinou otázku', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));
    HoldTurns::consumers();
    [$appointment] = HoldTurns::appointments($scene);

    // G1: žádný návrh „smím podržet?“; jedna otázka potvrdit / jiný čas / odmítnout, předání nahrazuje.
    expect(Turns::steps($scene->company))->toContain('gate_decision:execute')
        ->and($appointment->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($appointment->hold_expires_at?->eq(Appointments::at('2026-11-10 12:00')))->toBeTrue()
        ->and(array_column($scene->events(), 'type'))->toBe(['appointment.requested'])
        ->and(HoldTurns::questions($scene))->toBe(['appointment_request'])
        ->and(HoldTurns::otherProposals($scene))->toBe([])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith('Termín je podržený a čeká na potvrzení řemeslníka do hold_expires_at.')
        // Lhůta je pro model v pásmu firmy (#621): 12:00 v Praze, ne 11:00+00:00.
        ->and(HoldTurns::facts($result))->toBe(['appointment_id' => $appointment->id, 'state' => 'awaiting_tradesman', 'hold_expires_at' => '2026-11-10T12:00:00+01:00', 'new_enquiry_job_id' => null])
        // Model odpověď neposlal, proto šablona předání; termín přes tvrzení je v `SlotAppointmentClaimTest`.
        ->and(Turns::outbound($scene->company, HoldTurns::room($scene)))->toHaveCount(1);
});

it('zakázka s domluveným termínem: další návštěva se podrží a výsledek řekne, že domluvený platí dál (#137)', function (bool $granted) {
    $scene = Appointments::scene();
    $agreed = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    GrantedAreas::install($granted, onlyFor: $scene->customerId);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 14:00'), $scene->jobId));

    $second = HoldTurns::appointments($scene)[1];
    expect($result->isError)->toBeFalse()
        ->and($result->text)->toContain('Je to další návštěva: domluvený termín téže zakázky (agreed_appointments) platí dál a tohle ho nenahrazuje.')
        ->and(HoldTurns::facts($result)['agreed_appointments'])->toBe([['id' => $agreed, 'state' => 'agreed', 'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]]])
        ->and([$second->state, $second->replaces_appointment_id])->toBe([$granted ? AppointmentState::Agreed : AppointmentState::AwaitingTradesman, null])
        ->and($scene->load($agreed)->state)->toBe(AppointmentState::Agreed);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('vícedenní práce, která už začala, ale neskončila, platí dál; hovor dostane její časy i slovy (#137)', function () {
    $scene = Appointments::scene();
    $work = Appointments::id(Appointments::ok($scene->hold($scene->tradesman(), [Appointments::slot('2026-11-11 09:00', 120), Appointments::slot('2026-11-12 09:00', 120)], AppointmentKind::Work)));
    Appointments::ok($scene->confirm($scene->customer(), $work));
    $this->travelTo(Appointments::at('2026-11-11 12:00'));
    GrantedAreas::install(false);
    PhoneTestMode::register();
    FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-13 14:00'), $scene->jobId)), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);

    Turns::run($scene->company, HoldTurns::room($scene), AssistantMode::Phone);

    expect(HoldTurns::facts(RecordingDecision::output('call_hold'))['agreed_appointments'])->toBe([['id' => $work, 'state' => 'agreed', 'parts' => [
        ['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T11:00:00+01:00', 'spoken' => 've středu jedenáctého listopadu v devět hodin'],
        ['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T11:00:00+01:00', 'spoken' => 've čtvrtek dvanáctého listopadu v devět hodin'],
    ]]]);
});

it('další návštěva, která se kryje s čekajícím termínem: výsledek řekne srážku i to, že domluvený platí (#137)', function () {
    $scene = Appointments::scene();
    $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $other = $scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-11 14:00'));
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 14:00'), $scene->jobId));

    expect($result->text)->toContain('Kryje se s jiným čekajícím termínem a srážku rozhodne řemeslník. Je to další návštěva:')
        ->and(HoldTurns::facts($result))->toHaveKeys(['agreed_appointments', 'free_slots']);
});

it('proběhlou, jen čekající ani cizí návštěvu výsledek podržení jako platnou neuvádí (#137)', function () {
    $scene = Appointments::scene();
    $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $this->travelTo(Appointments::at('2026-11-11 12:00'));
    $scene->held($scene->customer(), Appointments::slot('2026-11-13 09:00'));
    $other = $scene->otherCustomer();
    $other->agreed(Appointments::slot('2026-11-13 11:00'));
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-13 14:00'), $scene->jobId));

    expect($result->isError)->toBeFalse()
        ->and($result->text)->not->toContain('další návštěva')
        ->and(HoldTurns::facts($result))->not->toHaveKey('agreed_appointments');
});

it('řemeslník odpoví na otázku k podržení: potvrdit termín domluví, odmítnout ho uvolní', function (string $option, AppointmentState $state) {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));
    $question = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->sole());

    Proposals::answer($scene->company, $scene->workerId, $question->id, ['option' => $option]);
    HoldTurns::consumers();

    expect(HoldTurns::appointments($scene)[0]->state)->toBe($state);
})->with([
    'potvrdit' => ['confirm', AppointmentState::Agreed],
    'odmítnout' => ['decline', AppointmentState::Released],
]);

it('otázka k podržení se stáhne, když řemeslník termín vyřídí jinde (potvrdí ho v aplikaci)', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    Appointments::ok($scene->confirm($scene->tradesman(), HoldTurns::appointments($scene)[0]->id));
    HoldTurns::consumers();

    expect(CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->sole()->status->value))->toBe('withdrawn');
});

it('s povolením oblasti je termín rovnou domluvený a zpráva řemeslníkovi to řekne podle stavu', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    expect(Turns::steps($scene->company))->toContain('gate_decision:execute_and_notify')
        ->and(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(array_column($scene->events(), 'type'))->toBe(['appointment.requested', 'appointment.agreed'])
        ->and(HoldTurns::otherProposals($scene))->toBe([['notice', 'Domluvila jsem termín středa 11. 11. v 9:00. Když se ti nehodí, napiš mi a zruším ho.']])
        ->and(HoldTurns::questions($scene))->not->toContain('appointment_request')
        ->and($result->text)->toStartWith('Termín je domluvený a řemeslník dostal zprávu.');
});

// Review #404, L7: zpráva řemeslníkovi mluví v rodě parťáka firmy (persona), ne natvrdo.
it('parťák muž: zpráva řemeslníkovi je v mužském rodě', function () {
    app()->instance(AssistantPersonas::class, new class implements AssistantPersonas
    {
        public function of(string $companyId): AssistantPersona
        {
            return new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Informal);
        }
    });
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    expect(HoldTurns::otherProposals($scene))->toBe([['notice', 'Domluvil jsem termín středa 11. 11. v 9:00. Když se ti nehodí, napiš mi a zruším ho.']]);
});

// Review #401, S2: G2 „s povolením rovnou domluvená práce“ přes skutečný nástroj (druh `work`, víc částí).
it('s povolením oblasti je i práce o víc částech rovnou domluvená a zpráva řemeslníkovi to řekne', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);
    $parts = [Appointments::slot('2026-11-12 09:00', 120), Appointments::slot('2026-11-13 09:00', 120)];

    $result = HoldTurns::turn($scene, HoldTurns::input($parts, $scene->jobId, kind: 'work'));
    [$appointment] = HoldTurns::appointments($scene);

    expect(Turns::steps($scene->company))->toContain('gate_decision:execute_and_notify')
        ->and([$appointment->kind->value, $appointment->state])->toBe(['work', AppointmentState::Agreed])
        ->and(CompanyContext::run($scene->company->id, fn () => $appointment->days()->count()))->toBe(2)
        ->and($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith('Termín je domluvený a řemeslník dostal zprávu.')
        ->and(HoldTurns::otherProposals($scene))->toBe([['notice', 'Domluvila jsem termín čtvrtek 12. 11. v 9:00. Když se ti nehodí, napiš mi a zruším ho.']]);
});

it('po odmítnutí v hovoru má každý náhradní čas i frázi pro zákazníka', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    PhoneTestMode::register();
    $input = HoldTurns::input(Appointments::slot('2026-11-09 14:00'), $scene->jobId);
    FakeModel::swap([HoldTurns::call($input), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);

    Turns::run($scene->company, HoldTurns::room($scene), AssistantMode::Phone);

    $slots = HoldTurns::facts(RecordingDecision::output('call_hold'))['free_slots'];
    expect($slots[0])->toBe([
        'starts_at' => '2026-11-10T08:00:00+01:00',
        'ends_at' => '2026-11-10T09:00:00+01:00',
        'spoken' => 'v úterý desátého listopadu v osm hodin',
    ])->and($slots[1]['spoken'])->toBe('ve středu jedenáctého listopadu v osm hodin');
});

it('dnešní čas se nepodrží a model dostane volné časy od zítřka', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-09 14:00'), $scene->jobId));

    expect(HoldTurns::appointments($scene))->toBe([])
        ->and($result->isError)->toBeTrue()
        ->and($result->text)->toStartWith('Termín se nepodržel: Takový čas se nenabízí')
        ->and(HoldTurns::freeSlots($result))->toBe(['2026-11-10 08:00', '2026-11-11 08:00'])
        // Volné časy jdou modelu v pásmu firmy (#621), aby je zákazníkovi neřekl o hodinu posunuté.
        ->and(HoldTurns::facts($result)['free_slots'][0])->toBe(['starts_at' => '2026-11-10T08:00:00+01:00', 'ends_at' => '2026-11-10T09:00:00+01:00']);
});

it('firma v jiném pásmu: volné časy i lhůta podržení mají její posun, ne pražský (#621)', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    CompanyActions::run($scene->company, new SetRawTimezone('Asia/Tokyo'));
    // Teď je v Tokiu pondělí přesně 18:00: úterý se už nestihne ověřit (úterní 7:00 se odmítne), první volný čas
    // je středa 8:00 tokijského času a lhůta jeho podržení úterý 12:00 tokijského času.
    FakeModel::swap([
        HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-09 23:00'), $scene->jobId)),
        HoldTurns::retry(fn (array $facts) => ['kind' => 'survey', 'parts' => [$facts['free_slots'][0]], 'job_id' => $scene->jobId, 'title' => null]),
        Reply::withText('Hotovo.'),
        ReplyTurns::forcedFails(),
    ]);

    Turns::run($scene->company, HoldTurns::room($scene));

    expect(HoldTurns::facts(RecordingDecision::output('call_hold'))['free_slots'][0])
        ->toBe(['starts_at' => '2026-11-11T08:00:00+09:00', 'ends_at' => '2026-11-11T09:00:00+09:00'])
        ->and(HoldTurns::facts(RecordingDecision::output('call_hold_retry'))['hold_expires_at'])->toBe('2026-11-10T12:00:00+09:00');
});

// Review #401, S1: čas, který podržet nejde, se u nové poptávky ověří dřív, než poptávka vznikne.
it('dnešní čas u nové poptávky poptávku nezaloží: nevznikne zakázka ani termín', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-09 14:00'), null, 'Zaměření koupelny'));

    expect(HoldTurns::enquiries($scene))->toBe([])
        ->and(HoldTurns::appointments($scene))->toBe([])
        ->and($result->isError)->toBeTrue()
        ->and($result->text)->toStartWith('Termín se nepodržel: Takový čas se nenabízí')
        ->and(HoldTurns::facts($result))->not->toHaveKey('new_enquiry_job_id')
        ->and(HoldTurns::freeSlots($result))->toBe(['2026-11-10 08:00', '2026-11-11 08:00']);
});

it('žádost bez otevřené zakázky založí poptávku zákazníka tahu s názvem z argumentu a termín k ní', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny'));
    [$enquiry] = HoldTurns::enquiries($scene);

    expect([$enquiry->customer_person_id, $enquiry->title, $enquiry->status->value, $enquiry->source_channel])->toBe([$scene->customerId, 'Zaměření koupelny', 'enquiry', 'sms'])
        ->and(HoldTurns::appointments($scene)[0]->job_id)->toBe($enquiry->id)
        ->and(HoldTurns::facts($result)['new_enquiry_job_id'])->toBe($enquiry->id)
        // Zakázku nevybral kód z otevřených, vznikla nová (review #1206, S1).
        ->and(HoldTurns::facts($result))->not->toHaveKeys(['job_id', 'job_title']);
});

// Review #597, S2: název jde od zákazníka přes model do zakázky i do textů řemeslníkovi.
it('název nové poptávky z podržení je na jednom řádku bez řídicích znaků', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);

    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, "Zaměření\nkoupelny\u{202E}\x07"));

    expect(HoldTurns::enquiries($scene)[0]->title)->toBe('Zaměření koupelny');
});

it('název jen z řídicích znaků je jako žádný: nic se nezaloží a model dostane instruktivní chybu', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, "\u{202E}\x07"));

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toContain('nová poptávka potřebuje název')
        ->and(HoldTurns::enquiries($scene))->toBe([]);
});

// Review #401, L5: zpráva řemeslníkovi řekne i o poptávce, kterou nástroj založil (ze stavu, ne z druhu).
it('s povolením oblasti zpráva řemeslníkovi řekne, že k termínu vznikla nová poptávka', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny'));

    expect(HoldTurns::otherProposals($scene))->toBe([['notice', 'Domluvila jsem termín středa 11. 11. v 9:00. Když se ti nehodí, napiš mi a zruším ho. K termínu jsem založila novou poptávku.']]);
});

it('žádost k otevřené zakázce zákazníka poptávku nezaloží', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId, 'Zaměření koupelny'));

    expect(CompanyContext::run($scene->company->id, fn () => Job::query()->pluck('id')->all()))->toBe([$scene->jobId])
        ->and(HoldTurns::appointments($scene)[0]->job_id)->toBe($scene->jobId);
});

// #1188: s jednou otevřenou zakázkou určí zakázku sdílené místo poptávky, ne `job_id: null` jako „nová práce“.
it('job_id null u zákazníka s jedinou otevřenou zakázkou: termín patří k ní a druhá poptávka nevznikne', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny'));

    expect(HoldTurns::enquiries($scene))->toBe([])
        ->and(HoldTurns::appointments($scene)[0]->job_id)->toBe($scene->jobId)
        ->and(HoldTurns::facts($result)['new_enquiry_job_id'])->toBeNull();
});

// Review #1206, S1: když zakázku vybral kód, model se z výsledku dozví, u které práce termín visí.
it('job_id null s jedinou otevřenou zakázkou: výsledek podržení nese job_id a název zakázky, kterou vybral kód', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Výměna baterie'));

    expect($result->isError)->toBeFalse()
        ->and(HoldTurns::facts($result))->toMatchArray(['job_id' => $scene->jobId, 'job_title' => 'Koupelna Nováková', 'new_enquiry_job_id' => null])
        ->and($result->text)->toContain('Zakázku určil kód')
        // Kolo 2, S1: termín už stojí, znovu podržet ve stejném čase nepůjde; jinou práci řekne řemeslníkovi.
        ->and($result->text)->toContain('ask_tradesman')
        ->and($result->text)->not->toContain('termín podrž s jejím job_id');
});

// Review #1206, kolo 2, L1: název zakázky může zadat i řemeslník, do textu pro model jde na jednom řádku.
it('název zakázky, kterou vybral kód, je ve výsledku podržení na jednom řádku bez řídicích znaků', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    $jobId = Jobs::create($scene->company, $scene->customerId, "Koupelna\nNováková\u{202E}\x07");
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Výměna baterie'));

    expect(HoldTurns::facts($result))->toMatchArray(['job_id' => $jobId, 'job_title' => 'Koupelna Nováková'])
        ->and($result->text)->not->toContain("\u{202E}");
});

it('job_id null s jedinou otevřenou zakázkou: i odmítnuté podržení nese job_id a název zakázky, kterou vybral kód', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-09 14:00'), null, 'Výměna baterie'));

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toStartWith('Termín se nepodržel: Takový čas se nenabízí')
        ->and($result->text)->toContain('Zakázku určil kód')
        ->and(HoldTurns::facts($result))->toMatchArray(['job_id' => $scene->jobId, 'job_title' => 'Koupelna Nováková'])
        // Nic nestojí, takže jinou práci jde založit a podržet s jejím job_id.
        ->and($result->text)->toContain('termín podrž s jejím job_id')
        ->and(HoldTurns::appointments($scene))->toBe([]);
});

it('zakázku vybral model: výsledek podržení job_id ani název zakázky nenese', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    expect(HoldTurns::facts($result))->not->toHaveKeys(['job_id', 'job_title'])
        ->and($result->text)->not->toContain('Zakázku určil kód');
});

it('job_id null u zákazníka s víc otevřenými zakázkami: nic se nepodrží a model dostane, ať zakázku vybere', function () {
    $scene = Appointments::scene();
    Jobs::create($scene->company, $scene->customerId, 'Oprava schodů');
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření koupelny'));

    expect($result->text)->toBe(EnquiryOfTurn::MANY_JOBS)
        ->and(HoldTurns::appointments($scene))->toBe([])
        ->and(HoldTurns::enquiries($scene))->toHaveCount(1);
});

// Review #401, L1: `job_id` musí být mezi otevřenými zakázkami zákazníka tahu (G5), jinak se nic nestane.
it('zakázka, která není otevřenou zakázkou zákazníka tahu: nic se nepodrží ani nezaloží', function (Closure $jobId) {
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $planted = $jobId($scene);
    BlindFake::knows($planted, 'zakázka mimo otevřené zakázky zákazníka je záměrně podstrčená, test hlídá odmítnutí');

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $planted));

    expect($result->text)->toBe(EnquiryOfTurn::NOT_OPEN_JOB)
        ->and(HoldTurns::appointments($scene))->toBe([])
        ->and(HoldTurns::enquiries($scene))->toBe([]);
})->with([
    'uzavřená zakázka zákazníka' => [function (Appointments $scene) {
        Appointments::ok(CompanyActions::run($scene->company, new OverrideJobStatus($scene->jobId, JobStatus::Lost, 1, CloseReason::CustomerRejected)));

        return $scene->jobId;
    }],
    'neexistující zakázka' => [fn (Appointments $scene) => (string) Str::uuid7()],
]);

it('zakázka jiného zákazníka z argumentu modelu: brána volání odmítne a nic se nepodrží', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    BlindFake::knows($other->jobId, 'zakázka jiného zákazníka je záměrně podstrčená, test hlídá bránu');
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $other->jobId));

    expect(Turns::steps($scene->company))->toContain('gate_decision:reject')
        ->and($result->text)->toBe(CustomerScopeStep::OTHER_CUSTOMER)
        ->and(HoldTurns::appointments($scene))->toBe([]);
});

it('zákazník chce termín práce: volný čas bez povolení čeká na potvrzení z karty', function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-09T23:30:00Z'));
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);
    $room = (string) Rooms::sms($scene->company, '777123456', 'Mohl byste se ve čtvrtek v devět zastavit na dvouhodinovou opravu podlahy?')->roomId;
    $slot = Appointments::slot('2026-11-12 09:00', 120);
    $model = FakeModel::swap([
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'work', 'from' => '2026-11-12', 'to' => '2026-11-12'], id: 'call_work_slots'),
        function () use ($slot): Reply {
            $windows = json_decode(RecordingDecision::output('call_work_slots')->text, true, flags: JSON_THROW_ON_ERROR)['body']['windows'];
            expect($windows)->toHaveCount(1)->and($windows[0])->toMatchArray(['starts_at' => '2026-11-12T08:00:00+01:00', 'ends_at' => '2026-11-12T16:00:00+01:00']);

            return HoldTurns::call(HoldTurns::input($slot, null, 'Oprava podlahy', 'work'));
        },
        ReplyTurns::call('Ověřím to s řemeslníkem.'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);

    [$appointment] = HoldTurns::appointments($scene);
    [$enquiry] = HoldTurns::enquiries($scene);
    expect($model->prompts()[0]->system)->toContain('"today": "2026-11-10"', '"weekday": "úterý"')
        ->and($appointment->kind)->toBe(AppointmentKind::Work)
        ->and($appointment->job_id)->toBe($enquiry->id)
        ->and($appointment->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and($appointment->hold_expires_at?->eq(Appointments::at('2026-11-11 12:00')))->toBeTrue()
        ->and(HoldTurns::questions($scene))->toBe(['appointment_request'])
        ->and(Turns::outbound($scene->company, $room))->toHaveCount(1)
        ->and(Turns::outbound($scene->company, $room)[0]['body'])->toContain('Ověřím to s řemeslníkem.');

    $question = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->sole());
    Proposals::answer($scene->company, $scene->workerId, $question->id, ['option' => 'confirm']);
    HoldTurns::consumers();

    expect($scene->load($appointment->id)->state)->toBe(AppointmentState::Agreed);
});

it('obsazený čas práce se nepodrží ani nezaloží poptávku a žádost se předá', function () {
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-12 09:00+01,2026-11-12 11:00+01)']);
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-12 09:00', 120), null, 'Oprava podlahy', 'work'));

    expect($result->isError)->toBeTrue()
        ->and(HoldTurns::appointments($scene))->toBe([])
        ->and(HoldTurns::enquiries($scene))->toBe([])
        ->and(HoldTurns::questions($scene))->toBe(['handoff']);
});

it('v hovoru (režim phone) práce bez povolení také čeká na potvrzení řemeslníka', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    PhoneTestMode::register();
    FakeModel::swap([HoldTurns::call(HoldTurns::input([Appointments::slot('2026-11-12 09:00', 120), Appointments::slot('2026-11-13 09:00', 120)], $scene->jobId, null, 'work')), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);

    Turns::run($scene->company, HoldTurns::room($scene), AssistantMode::Phone);
    [$appointment] = HoldTurns::appointments($scene);

    $facts = HoldTurns::facts(RecordingDecision::output('call_hold'));
    expect($facts['parts'])->toBe([
        ['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T11:00:00+01:00', 'spoken' => 've čtvrtek dvanáctého listopadu v devět hodin'],
        ['starts_at' => '2026-11-13T09:00:00+01:00', 'ends_at' => '2026-11-13T11:00:00+01:00', 'spoken' => 'v pátek třináctého listopadu v devět hodin'],
    ])
        ->and($facts['hold_expires_at'])->toBe('2026-11-10T12:00:00+01:00')
        ->and($facts['spoken_hold_expires_at'])->toBe('v úterý desátého listopadu ve dvanáct hodin')
        ->and(array_column(Turns::all($scene->company), 'mode'))->toBe(['phone'])
        ->and(Turns::steps($scene->company))->toContain('gate_decision:execute')
        ->and($appointment->kind)->toBe(AppointmentKind::Work)
        ->and($appointment->job_id)->toBe($scene->jobId)
        ->and($appointment->state)->toBe(AppointmentState::AwaitingTradesman)
        ->and(HoldTurns::questions($scene))->toBe(['appointment_request']);
});

it('ve firmě s víc členy parťák nehádá, kdo pojede: nic nepodrží a předá řemeslníkovi', function () {
    $scene = Appointments::scene();
    Companies::addMember($scene->company, Companies::user());
    GrantedAreas::install(false);

    $result = HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    expect($result->text)->toBe(HoldScene::NO_WORKER)
        ->and(HoldTurns::appointments($scene))->toBe([])
        ->and(HoldTurns::questions($scene))->toBe(['handoff']);
});

it('místnost bez člověka termín nedostane: předání řemeslníkovi', function () {
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    // SMS bez čísla: místnost bez člověka.
    $room = (string) Rooms::sms($scene->company, null, 'Můžete ve středu?')->roomId;
    FakeModel::swap([Reply::withToolCall(HoldAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Zaměření'), id: 'call_hold'), Reply::withText('Hotovo.')]);

    Turns::run($scene->company, $room);

    expect(RecordingDecision::output('call_hold')->text)->toBe(EnquiryOfTurn::NO_CUSTOMER)
        ->and(HoldTurns::appointments($scene))->toBe([])
        ->and(HoldTurns::questions($scene))->toBe(['handoff']);
});

it('pokyny režimu zákazník jmenují nástroje a tvrzení, kterými se termín nabízí a drží (#812)', function () {
    expect(app(CustomerMode::class)->instructions())->toContain(HoldAppointmentTool::NAME, FreeSlotsTool::NAME, FreeWindowClaim::NAME);
});

it('novou návštěvu od změny domluvené rozlišují pokyny i popisy obou nástrojů stejně (#137)', function () {
    expect(app(CustomerMode::class)->instructions())->toContain('podrž ho: novou návštěvu přes hold_appointment, změnu domluveného termínu přes move_agreed_time.')
        ->and(ConfirmOfferedTimeTool::NOT_OFFERED)->toContain('novou návštěvu nástrojem hold_appointment, změnu domluveného termínu nástrojem move_agreed_time.')
        ->and(app(HoldAppointmentTool::class)->definition()->description)->toContain('novou návštěvu', 'Změna domluveného termínu je move_agreed_time.')
        ->and(MoveAgreedTimeTool::DESCRIPTION)->toContain('který si sám vybral nebo přesně řekl. Když čas neřekl nebo jeho čas volný není, nabídni mu nejdřív dva volné časy.');
});
