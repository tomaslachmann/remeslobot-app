<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Tools\AgreedTime\Cancel\CancelAgreedTimeTool;
use App\Domain\Assistant\Tools\AgreedTime\Change\ChangeAppointmentTimeTool;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\CreateAppointment\HeldReachDetails;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\RelayBillingDetails\RelayBillingDetailsTool;
use App\Domain\Assistant\Tools\SaveCustomerContact\SaveCustomerContactTool;
use App\Domain\Assistant\Tools\WithdrawHeldTime\WithdrawHeldTimeTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\Contents\AppointmentRequest\RequestContent;
use App\Domain\Proposals\Types\Question\QuestionContent;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Opora z tahu (#745, zakladatel: „Opora z tahu (Recommended)“): kontrola odpovědi dostane od kódu, co se
 * v tomhle tahu doopravdy stalo u řemeslníka. Co to podepře, posuzuje kontrolní volání modelu, tady je
 * fake: testy hlídají, co kontrola dostane a že v tom nejsou slova zákazníka.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

/**
 * Podklady `reached_tradesman` z prvního kontrolního volání.
 *
 * @return list<array<string, mixed>>
 */
function reachedFacts(FakeModel $model): array
{
    return array_values(array_filter(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]), fn (array $claim) => $claim['kind'] === ClaimCheck::REACHED_TRADESMAN));
}

/**
 * @param  array<string, mixed>  $details  fakta, která k události říká její nástroj (#1179)
 * @return list<array{kind: string, content: array<string, string>}>
 */
function reached(string $event, array $details = []): array
{
    return [['kind' => ClaimCheck::REACHED_TRADESMAN, 'content' => ['event' => $event, ...$details]]];
}

/**
 * Podklad podržení čekajícího na řemeslníka (#1179): čas je zákazníkovi podržený a potvrzení dostane zvlášť;
 * den a hodinu podrženého času nese termín, jak ho zná kód (výchozí je středa 11. 11. 9–10), a u přesunu i domluvený
 * termín `$replaces`, který nový čas nahradí (#137).
 */
function heldForCustomer(string $startsAt = '2026-11-11T09:00:00+01:00', string $endsAt = '2026-11-11T10:00:00+01:00', ?array $replaces = null): array
{
    return reached(CreateAppointmentTool::REACHED, ['held_for' => 'customer', 'awaiting' => 'tradesman_confirmation', 'on_confirmation' => 'customer_notified', 'parts' => [['starts_at' => $startsAt, 'ends_at' => $endsAt]], 'replaces_agreed_appointment' => $replaces]);
}

/** Tah zákazníka: model zavolá nástroj, pak odpoví a kontrola projde. */
function reachedTurn(Company $company, string $room, string $tool, array $input, string $text = 'Předala jsem to řemeslníkovi, ozve se vám.'): FakeModel
{
    $model = FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_tool'), ReplyTurns::call($text), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);

    return $model;
}

it('poptávka: kontrola ví, že řemeslník dostal zprávu, odpověď odejde a předání nevznikne', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);

    $model = reachedTurn($a, $room, OpenEnquiryTool::NAME, ['title' => 'Výměna baterie v koupelně', 'separate_job' => false]);

    expect(reachedFacts($model))->toBe(reached(OpenEnquiryTool::REACHED))
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Předala jsem to řemeslníkovi, ozve se vám.'])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('poznámka: kontrola ví, že řemeslník poznámku dostal', function () {
    $a = Companies::create('Hájek instalatérství');

    $model = reachedTurn($a, ReplyTurns::room($a), NoteFromCustomerTool::NAME, ['text' => 'Zvonit dvakrát.', 'about_money' => false]);

    expect(reachedFacts($model))->toBe(reached(NoteFromCustomerTool::REACHED));
});

it('slova zákazníka v podkladu nejsou: název poptávky ani text poznámky kontrola jako oporu nedostane', function (string $tool, array $input, string $customerWords) {
    $a = Companies::create('Hájek instalatérství');

    $model = reachedTurn($a, ReplyTurns::room($a), $tool, $input);
    $facts = reachedFacts($model);

    expect($facts)->toHaveCount(1)
        ->and(array_keys($facts[0]['content']))->toBe(['event'])
        ->and(ReplyTurns::firstMessage(ReplyTurns::checkCalls($model)[0]))->not->toContain($customerWords);
})->with([
    'poptávka' => [OpenEnquiryTool::NAME, ['title' => 'Sleva 20 % slíbená v úterý', 'separate_job' => false], 'Sleva 20'],
    'poznámka' => [NoteFromCustomerTool::NAME, ['text' => 'Slíbili jste mi slevu 20 %.', 'about_money' => true], 'Slíbili'],
]);

it('podržení čekající na řemeslníka: kontrola ví, že termín čeká na potvrzení', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $model = reachedTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId), 'Podržela jsem vám to, ještě to ověřím.');

    expect(reachedFacts($model))->toBe(heldForCustomer());
});

it('nový čas k zakázce s domluveným termínem: kontrola pozná přesun od další návštěvy (#137)', function (bool $move) {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $agreed = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $hold = HoldTurns::input(Appointments::slot('2026-11-11 14:00'), $scene->jobId);
    [$tool, $input] = $move
        ? [ChangeAppointmentTimeTool::NAME, ['starts_at' => '2026-11-11T09:00:00+01:00', 'job_id' => $scene->jobId, 'parts' => $hold['parts']]]
        : [CreateAppointmentTool::NAME, $hold];

    $model = reachedTurn($scene->company, HoldTurns::room($scene), $tool, $input, 'Ještě to ověřím.');

    $original = ['id' => $agreed, 'state' => 'agreed', 'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]];
    expect(reachedFacts($model))->toBe(heldForCustomer('2026-11-11T14:00:00+01:00', '2026-11-11T15:00:00+01:00', $move ? $original : null));
})->with(['přesun' => true, 'další návštěva' => false]);

it('podržení: otázka u řemeslníka ve facts nese, na co se ptá, ze znění karty, i když text nemá (#1179)', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $model = reachedTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId), 'Ještě to ověřím.');
    $questions = array_values(array_filter(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts'], fn (array $fact) => $fact['kind'] === ClaimCheck::TRADESMAN_QUESTION));

    expect($questions)->toHaveCount(1)
        ->and($questions[0]['content'])->not->toHaveKey('text')
        ->and($questions[0]['content']['question'])->toBe((new RequestContent)->plainQuestion([]))
        ->not->toContain('(confirm)')->not->toContain('(propose)')->not->toContain('(decline)');
});

it('otázka položená jiným tahem znění nedostane, ani bez textu (#1179, zakladatel: „Text jen z tahů zákazníka“)', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $room = HoldTurns::room($scene);
    reachedTurn($scene->company, $room, CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId), 'Ještě to ověřím.');
    $waiting = (string) CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->where('type', 'question')->value('id'));
    Rooms::sms($scene->company, '777123456', 'Tak co, platí to?');
    $model = FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $waiting], id: 'call_wait'),
        ReplyTurns::call('Ještě čekám, až to pan Novák potvrdí.'), ReplyTurns::checkPasses(),
    ]);

    Turns::run($scene->company, $room);
    $questions = array_values(array_filter(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts'], fn (array $fact) => $fact['kind'] === ClaimCheck::TRADESMAN_QUESTION));

    expect(array_column(array_column($questions, 'content'), 'id'))->toBe([$waiting])
        ->and($questions[0]['content'])->not->toHaveKey('question');
});

it('termín, který řemeslník mezitím potvrdil nebo odmítl, čas podržení nedá (#1179)', function (Closure $meanwhile) {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Customer, RoomSubject::NAME, HoldTurns::room($scene), null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $results = [new Result(Outcome::Ok, null, ['appointment_id' => $id])];
    $before = HeldReachDetails::of($turn, $results);

    $meanwhile($scene, $id);

    expect(reached(CreateAppointmentTool::REACHED, $before))->toBe(heldForCustomer())
        ->and(HeldReachDetails::of($turn, $results))->toBe(array_diff_key($before, ['parts' => true, 'replaces_agreed_appointment' => true]));
})->with([
    'potvrzený' => [fn (Appointments $scene, string $id) => $scene->confirm($scene->tradesman(), $id)],
    'odmítnutý' => [fn (Appointments $scene, string $id) => $scene->decline($scene->tradesman(), $id)],
]);

it('přijetí času, podržení a odpověď o podržení: kontrola dostane strukturovanou oporu, zákazník odpověď a žádné předání (#1179)', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $room = HoldTurns::room($scene);
    Rooms::sms($scene->company, '777123456', 'Ve středu v 9 mi to vyhovuje.');
    $text = 'Děkuju, termín vám držím a čeká na potvrzení řemeslníka. Ozvu se vám, až ho potvrdí.';

    $model = reachedTurn($scene->company, $room, CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId), $text);

    expect(RecordingDecision::output('call_tool')->isError)->toBeFalse()
        ->and(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['reply'])->toBe($text)
        ->and(reachedFacts($model))->toBe(heldForCustomer())
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([$text])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(HoldTurns::questions($scene))->toBe([RequestContent::NAME]);
});

it('podklad nese jen fakta z kódu: čas z podrženého termínu, žádné údaje z volání ani slova zákazníka', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    // Zákazník bez otevřené zakázky, aby podržení opravdu založilo poptávku s tímto názvem (#1188, review #1206, L1).
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);

    $model = reachedTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Sleva 20 % slíbená v úterý'), 'Ještě to ověřím.');

    $check = ReplyTurns::firstMessage(ReplyTurns::checkCalls($model)[0]);

    expect(array_map(fn ($job) => $job->title, HoldTurns::enquiries($scene)))->toBe(['Sleva 20 % slíbená v úterý'])
        ->and(reachedFacts($model))->toBe(heldForCustomer())
        ->and($check)->not->toContain('Sleva 20');
});

it('podklad nese den a hodinu termínu, který podržení založilo (#1179)', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $model = reachedTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-12 09:00'), $scene->jobId), 'Podržela jsem vám čtvrtek v 9 hodin.');

    expect(reachedFacts($model))->toBe(heldForCustomer('2026-11-12T09:00:00+01:00', '2026-11-12T10:00:00+01:00'));
});

it('podržení se srážkou: termín čeká i s povolením oblasti a podklad dojde přes zprávu řemeslníkovi', function (bool $granted) {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-11 09:00'));
    GrantedAreas::install($granted, onlyFor: $granted ? $scene->customerId : null);

    $model = reachedTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId), 'Ještě to ověřím.');

    expect(reachedFacts($model))->toBe(heldForCustomer())
        ->and(Turns::steps($scene->company))->toContain($granted ? 'gate_decision:execute_and_notify' : 'gate_decision:execute');
})->with(['bez povolení' => [false], 's povolením' => [true]]);

it('domluvený termín podklad nedá: ten dokládá tvrzení appointment', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(true, onlyFor: $scene->customerId);

    $model = reachedTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId), 'Hotovo.');

    expect(reachedFacts($model))->toBe([]);
});

it('co v tahu nenastalo, oporu nemá: bez volání nástroje podklad není a odpověď s nálezem neodejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Ozve se vám.'), ReplyTurns::checkFinds('Ozve se vám'), ReplyTurns::call('Kde to je?', [], 'call_second'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);

    expect(reachedFacts($model))->toBe([])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?']);
});

it('nástroj, který selhal, podklad nedá', function (Closure $failing) {
    $model = $failing->call($this);

    // Sloupec, ne podklad kontroly: v místnosti bez člověka odpověď ke kontrole vůbec nedojde.
    expect(RecordingDecision::output('call_tool')->isError)->toBeTrue()
        ->and(DB::connection(Connections::OWNER)->table('assistant_turn_steps')->whereNotNull('reached_tradesman')->count())->toBe(0)
        ->and(ReplyTurns::checkCalls($model) === [] ? [] : reachedFacts($model))->toBe([]);
})->with([
    'poznámka bez textu' => [function () {
        $a = Companies::create('Hájek instalatérství');

        return reachedTurn($a, ReplyTurns::room($a), NoteFromCustomerTool::NAME, ['text' => '', 'about_money' => false]);
    }],
    'odmítnuté podržení: čas je obsazený' => [function () {
        $this->travelTo(Appointments::at('2026-11-09 10:00'));
        $scene = Appointments::scene();
        $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-12 09:00+01,2026-11-12 11:00+01)']);
        GrantedAreas::install(false);

        return reachedTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-12 09:00', 120), null, 'Oprava podlahy', 'work'));
    }],
    'poptávka bez známého zákazníka' => [function () {
        $a = Companies::create('Hájek instalatérství');

        return reachedTurn($a, (string) Rooms::sms($a, null, 'Potřebuju vyměnit baterii.')->roomId, OpenEnquiryTool::NAME, ['title' => 'Výměna baterie', 'separate_job' => false]);
    }],
]);

it('dvě volání téhož nástroje v tahu: podklad jen jednou', function () {
    $a = Companies::create('Hájek instalatérství');
    $model = FakeModel::swap([
        Reply::withToolCall(NoteFromCustomerTool::NAME, ['text' => 'Zvonit dvakrát.', 'about_money' => false], id: 'call_first'),
        Reply::withToolCall(NoteFromCustomerTool::NAME, ['text' => 'Pes je hodný.', 'about_money' => false], id: 'call_second'),
        ReplyTurns::call('Předala jsem to řemeslníkovi, ozve se vám.'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, ReplyTurns::room($a));

    expect(reachedFacts($model))->toBe(reached(NoteFromCustomerTool::REACHED));
});

it('co se stalo v dřívějším tahu, oporu nedá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    reachedTurn($a, $room, OpenEnquiryTool::NAME, ['title' => 'Výměna baterie', 'separate_job' => false]);
    Rooms::sms($a, '+420777123456', 'Tak co, už něco víte?');
    $model = FakeModel::swap([ReplyTurns::call('Ještě čekám.'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);

    expect(reachedFacts($model))->toBe([]);
});

it('podržení prošlo, ale otázku nešlo položit: řemeslník nic nedostal, podklad není', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $contents = array_values(array_filter(app(QuestionContents::class)->all(), fn (QuestionContent $content) => $content->name() !== RequestContent::NAME));
    app()->instance(QuestionContents::class, new QuestionContents($contents));

    $model = reachedTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId), 'Podržela jsem vám to.');

    expect(RecordingDecision::output('call_tool')->text)->toContain('Otázku nešlo položit')
        ->and(reachedFacts($model))->toBe([]);
});

it('kontrola: instrukce říká, co podklad dokládá a co nepodpírá', function () {
    $a = Companies::create('Hájek instalatérství');
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);

    Turns::run($a, ReplyTurns::room($a));

    expect(ReplyTurns::checkInstructions(ReplyTurns::checkCalls($model)[0]))->toContain(
        'Oporu potřebuje, co říká, že už se stalo (že to předal, že se zeptal, že podržel), a slib za řemeslníka (že se ozve, potvrdí, napíše, přijede).',
        'že mu to parťák předal a že se parťák nebo řemeslník ozve, bez určení kdy.',
        'Cenu, slevu, termín ani dostupnost nepodpírá.',
        'Dokládá jen tohle, a jen u té jedné věci, kterou událost pojmenovává (nová poptávka, poznámka, fakturační údaje, podržený termín): že mu to parťák předal',
        'Že parťák řemeslníkovi už předal něco dalšího nebo se na to zeptal (cena, sleva, reklamace, jiná práce), potřebuje tradesman_question k téže věci.',
        'Podržený termín smí být popsaný jen jako čekající na potvrzení; že je domluvený nebo potvrzený, je nález.',
        'U appointment_awaiting_tradesman říká content víc: held_for = customer znamená, že termín je zákazníkovi podržený, takže věta, že je podržený nebo že mu ho parťák drží, oporu má,',
        'i se dnem a hodinou podrženého času z content.parts (starts_at, ends_at); bez parts čas termínu podklad nedokládá;',
        'on_confirmation = customer_notified, že potvrzení dostane zákazník zvlášť zprávou, takže slib, že se mu parťák ozve nebo dá vědět, až řemeslník termín potvrdí, oporu má. Že potvrzený bude, nedokládá.',
        // Přesun: čekající nový čas nebere oporu domluvenému původnímu (#137).
        'Podržený nový čas nemění domluvený termín: tvrzení appointment se state agreed ho dokládá dál, i když je jeho čas jiný než v content.parts, protože původní termín platí, dokud řemeslník přesun nepotvrdí.',
        'Co v tahu nenastalo, oporu nemá: bez reached_tradesman a tradesman_question je „předal(a) jsem“ nález a to, že se řemeslník ozve, také, pokud to nedokládají slova řemeslníka v tradesman_words.',
        // Termíny, o kterých rozhoduje řemeslník, a dny pohledu do kalendáře (#1179).
        'awaiting_customer = za řemeslníka je čas vyřízený a čeká se jen na odpověď zákazníka; dokládá čas, který řemeslník zákazníkovi nabízí, ne domluvený termín, ten je až po přijetí zákazníkem.',
        'nebo že místo něj potvrdil jiný, z čehož plyne, že mu ten původní nevyhovuje',
        'Pohled do kalendáře platí jen pro dny v days podkladu calendar_checked (od from do to); čas v jiném dni jím podložený není.',
        'bez výpisu volných časů, který kontrola nedostává',
        'Na co se ptá, říká content.text nebo content.question',
        OpenEnquiryTool::REACHED.' = ',
        NoteFromCustomerTool::REACHED.' = ',
        RelayBillingDetailsTool::REACHED.' = dostal fakturační údaje od zákazníka ke schválení',
        CreateAppointmentTool::REACHED.' = ',
        // Stažení stojí až za obecnou větou: slib „ozve se“ nedědí (review #1266, L1), čas má z content.parts (L2).
        'Že potvrzený bude, nedokládá. '.WithdrawHeldTimeTool::REACHED.' = zákazníkův čekající termín se na jeho přání uvolnil a řemeslník o tom dostal jen zprávu',
        'i se dnem a hodinou uvolněného času z content.parts; jiný termín nedokládá a slib, že se parťák nebo řemeslník ozve, nedokládá.',
        // Zrušení domluveného termínu (#1605) má vlastní podklad se stejnou mezí.
        CancelAgreedTimeTool::REACHED.' = zákazníkův domluvený termín se na jeho přání zrušil a řemeslník o tom dostal jen zprávu',
        'i se dnem a hodinou zrušeného termínu z content.parts; jiný termín nedokládá a slib, že se parťák nebo řemeslník ozve, nedokládá.',
    );
});

it('samotné uložení kontaktu není předání: kontrola o něm žádný podklad nedostane a slib „ozve se“ neopře', function () {
    $a = Companies::create('Hájek instalatérství');
    $model = reachedTurn($a, ReplyTurns::room($a), SaveCustomerContactTool::NAME, ['name' => 'Karel Novák', 'phone' => '777123456']);

    expect(reachedFacts($model))->toBe([])
        ->and(DB::connection(Connections::OWNER)->table('assistant_turn_steps')->whereNotNull('reached_tradesman')->count())->toBe(0);
});

it('sloupec nese jen jméno události z kódu, u výsledku nástroje', function () {
    $a = Companies::create('Hájek instalatérství');
    $model = reachedTurn($a, ReplyTurns::room($a), OpenEnquiryTool::NAME, ['title' => 'Výměna baterie', 'separate_job' => false]);
    $steps = DB::connection(Connections::OWNER)->table('assistant_turn_steps');
    expect(reachedFacts($model))->toHaveCount(1);

    expect(fn () => (clone $steps)->where('kind', 'tool_result')->update(['reached_tradesman' => 'Zákazník: sleva 20 %']))->toThrow(QueryException::class)
        ->and(fn () => (clone $steps)->where('kind', 'model_reply')->update(['reached_tradesman' => 'enquiry_opened']))->toThrow(QueryException::class);
});
