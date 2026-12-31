<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Tools\AgreedTime\Change\ChangeAppointmentTimeTool;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Types\Question\Contents\AppointmentRequest\RequestContent;
use App\Domain\Proposals\Types\Question\QuestionContent;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
use Tests\Support\Rules;

/*
 * Opora z tahu (#745, #137, zakladatel 30. 12. 2026: „Úspěšně provedený nástroj je zdrojem pravdy o svém výsledku“):
 * kontrola odpovědi dostane výsledky nástrojů, které v tomhle tahu něco provedly, údaje bez vět, které Báře radí. Co to
 * podepře, posuzuje kontrolní volání modelu, tady je fake: testy hlídají, co kontrola dostane a že v tom nejsou slova zákazníka.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

/** Tah zákazníka: model zavolá nástroj, pak odpoví a kontrola projde. */
function toolTurn(Company $company, string $room, string $tool, array $input, string $text = 'Předala jsem to řemeslníkovi, ozve se vám.'): FakeModel
{
    $model = FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_tool'), ReplyTurns::call($text), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);

    return $model;
}

it('kontrola dostane výsledek nástroje, který v tahu něco provedl, jménem a textem jako Bára; odpověď odejde a předání nevznikne', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);

    $model = toolTurn($a, $room, OpenEnquiryTool::NAME, ['title' => 'Výměna baterie v koupelně', 'separate_job' => false]);

    expect(ReplyTurns::checkedResults($model))->toBe([[OpenEnquiryTool::NAME, RecordingDecision::output('call_tool')->text]])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Předala jsem to řemeslníkovi, ozve se vám.'])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('slova zákazníka v podkladu nejsou: název poptávky ani text poznámky kontrola jako oporu nedostane', function (string $tool, array $input, string $customerWords) {
    $a = Companies::create('Hájek instalatérství');

    $model = toolTurn($a, ReplyTurns::room($a), $tool, $input);

    expect(array_column(ReplyTurns::checkedResults($model), 0))->toBe([$tool])
        ->and(ReplyTurns::firstMessage(ReplyTurns::checkCalls($model)[0]))->not->toContain($customerWords);
})->with([
    'poptávka' => [OpenEnquiryTool::NAME, ['title' => 'Sleva 20 % slíbená v úterý', 'separate_job' => false], 'Sleva 20'],
    'poznámka' => [NoteFromCustomerTool::NAME, ['text' => 'Slíbili jste mi slevu 20 %.', 'about_money' => true], 'Slíbili'],
]);

it('podržení: kontrola ví, který čas je podržený a že čeká na řemeslníka; s povolením oblasti, že je domluvený', function (bool $granted, string $state) {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install($granted, onlyFor: $granted ? $scene->customerId : null);

    $model = toolTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-12 09:00'), $scene->jobId), 'Čtvrtek v 9 hodin.');

    [[$tool, $result]] = ReplyTurns::checkedResults($model);
    expect($tool)->toBe(CreateAppointmentTool::NAME)
        ->and(ReplyTurns::checkedJobs($model))->toBe(['Koupelna Nováková'])
        ->and($result)->toMatchArray(['state' => $state, 'tradesman_notified' => true, 'parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']]]);
})->with(['bez povolení' => [false, 'awaiting_tradesman'], 's povolením' => [true, 'agreed']]);

it('nový čas k zakázce s domluveným termínem: kontrola pozná přesun od další návštěvy podle nástroje (#137)', function (bool $move) {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $agreed = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $hold = HoldTurns::input(Appointments::slot('2026-11-11 14:00'), $scene->jobId);
    [$tool, $input] = $move
        ? [ChangeAppointmentTimeTool::NAME, ['starts_at' => '2026-11-11T09:00:00+01:00', 'job_id' => $scene->jobId, 'parts' => $hold['parts']]]
        : [CreateAppointmentTool::NAME, $hold];

    $model = toolTurn($scene->company, HoldTurns::room($scene), $tool, $input, 'Ještě to ověřím.');

    [[$used, $result]] = ReplyTurns::checkedResults($model);
    expect($used)->toBe($tool)
        ->and($result['parts'])->toBe([['starts_at' => '2026-11-11T14:00:00+01:00', 'ends_at' => '2026-11-11T15:00:00+01:00']])
        ->and($result['original_appointment']['id'] ?? null)->toBe($move ? $agreed : null);
})->with(['přesun' => true, 'další návštěva' => false]);

it('podržení: otázka u řemeslníka ve facts nese, na co se ptá, ze znění karty, i když text nemá (#1179)', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(false);

    $model = toolTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId), 'Ještě to ověřím.');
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
    toolTurn($scene->company, $room, CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId), 'Ještě to ověřím.');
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

it('název poptávky, kterou podržení založilo, stojí jen u zakázky, ne ve výsledku: napsala ho Bára podle zákazníka', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    // Zákazník bez otevřené zakázky, aby podržení opravdu založilo poptávku s tímto názvem (#1188, review #1206, L1).
    $scene = HoldTurns::withoutOpenJob(Appointments::scene());
    GrantedAreas::install(false);

    $model = toolTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null, 'Sleva 20 % slíbená v úterý'), 'Ještě to ověřím.');

    expect(array_map(fn ($job) => $job->title, HoldTurns::enquiries($scene)))->toBe(['Sleva 20 % slíbená v úterý'])
        ->and(ReplyTurns::checkedJobs($model))->toBe(['Sleva 20 % slíbená v úterý'])
        ->and(json_encode(ReplyTurns::checkedResults($model), JSON_UNESCAPED_UNICODE))->not->toContain('Sleva 20');
});

it('co v tahu nenastalo, oporu nemá: bez volání nástroje podklad není a odpověď s nálezem neodejde', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    $model = FakeModel::swap([ReplyTurns::call('Ozve se vám.'), ReplyTurns::checkFinds('Ozve se vám'), ReplyTurns::call('Kde to je?', [], 'call_second'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);

    expect(ReplyTurns::checkedResults($model))->toBe([])
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde to je?']);
});

it('nástroj, který selhal, podklad nedá', function (Closure $failing) {
    $model = $failing->call($this);

    expect(RecordingDecision::output('call_tool')->isError)->toBeTrue()
        ->and(// V místnosti bez člověka odpověď ke kontrole vůbec nedojde.
            ReplyTurns::checkCalls($model) === [] ? [] : ReplyTurns::checkedResults($model))->toBe([]);
})->with([
    'poznámka bez textu' => [function () {
        $a = Companies::create('Hájek instalatérství');

        return toolTurn($a, ReplyTurns::room($a), NoteFromCustomerTool::NAME, ['text' => '', 'about_money' => false]);
    }],
    'odmítnuté podržení: čas je obsazený' => [function () {
        $this->travelTo(Appointments::at('2026-11-09 10:00'));
        $scene = Appointments::scene();
        $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-12 09:00+01,2026-11-12 11:00+01)']);
        GrantedAreas::install(false);

        return toolTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-12 09:00', 120), null, 'Oprava podlahy', 'work'));
    }],
    'poptávka bez známého zákazníka' => [function () {
        $a = Companies::create('Hájek instalatérství');

        return toolTurn($a, (string) Rooms::sms($a, null, 'Potřebuju vyměnit baterii.')->roomId, OpenEnquiryTool::NAME, ['title' => 'Výměna baterie', 'separate_job' => false]);
    }],
]);

it('dvě volání v tahu: kontrola dostane oba výsledky v pořadí, jak nastaly', function () {
    $a = Companies::create('Hájek instalatérství');
    $model = FakeModel::swap([
        Reply::withToolCall(NoteFromCustomerTool::NAME, ['text' => 'Zvonit dvakrát.', 'about_money' => false], id: 'call_first'),
        Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Výměna baterie', 'separate_job' => false], id: 'call_second'),
        ReplyTurns::call('Předala jsem to řemeslníkovi, ozve se vám.'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($a, ReplyTurns::room($a));

    expect(array_column(ReplyTurns::checkedResults($model), 0))->toBe([NoteFromCustomerTool::NAME, OpenEnquiryTool::NAME]);
});

it('výsledek, ve kterém je jen znění od Báry, podklad nedá: otázka řemeslníkovi se dokládá zvlášť', function () {
    $a = Companies::create('Hájek instalatérství');

    $model = toolTurn($a, ReplyTurns::room($a), AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Platí sleva 20 %?']);

    expect(RecordingDecision::output('call_tool')->isError)->toBeFalse()
        ->and(array_column(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts'], 'kind'))->toContain(ClaimCheck::TRADESMAN_QUESTION)
        ->not->toContain(ClaimCheck::TOOL_RESULT);
});

it('nástroj, který jen čte, výsledek jako podklad nedá', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();

    $model = toolTurn($scene->company, HoldTurns::room($scene), FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-11'], 'Kdy se vám to hodí?');

    expect(RecordingDecision::output('call_tool')->isError)->toBeFalse()
        ->and(ReplyTurns::checkedResults($model))->toBe([]);
});

it('že věc už platí, výsledek dokládá, i když se nic nezapsalo: stejný čas znovu', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $model = toolTurn($scene->company, HoldTurns::room($scene), ChangeAppointmentTimeTool::NAME, ['starts_at' => '2026-11-11T09:00:00+01:00', 'job_id' => $scene->jobId, 'parts' => HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null)['parts']], 'Ten čas platí.');

    expect(RecordingDecision::output('call_tool')->text)->toStartWith(ChangeAppointmentTimeTool::ALREADY_AGREED)
        ->and(ReplyTurns::checkedResults($model)[0][1])->toMatchArray(['state' => 'agreed', 'parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]]);
});

it('rada ani dohoda řemeslníka se do podkladu nedostane: Bára je ve výsledku má, kontrola jen údaje', function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    Rules::id(Rules::agree($scene->company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']));
    Rules::id(Rules::agree($scene->company, 'notify', 'company', null, Rules::COMPOSED, ['mode' => 'log', 'about' => 'appointments']));

    $model = toolTurn($scene->company, HoldTurns::room($scene), CreateAppointmentTool::NAME, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId), 'Hotovo.');

    expect(RecordingDecision::output('call_tool')->text)->toContain('podle dohody')
        ->and(ReplyTurns::checkedResults($model)[0][1])->toMatchArray(['state' => 'agreed', 'tradesman_notified' => false])
        ->and(ReplyTurns::firstMessage(ReplyTurns::checkCalls($model)[0]))->not->toContain('podle dohody');
});

it('co se stalo v dřívějším tahu, oporu nedá', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($a);
    toolTurn($a, $room, OpenEnquiryTool::NAME, ['title' => 'Výměna baterie', 'separate_job' => false]);
    Rooms::sms($a, '+420777123456', 'Tak co, už něco víte?');
    $model = FakeModel::swap([ReplyTurns::call('Ještě čekám.'), ReplyTurns::checkPasses()]);

    Turns::run($a, $room);

    expect(ReplyTurns::checkedResults($model))->toBe([]);
});

it('čas je podržený, ale otázku nešlo položit: podklad údajem říká, že řemeslník nic nedostal', function (bool $move) {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    GrantedAreas::install(false);
    $contents = array_values(array_filter(app(QuestionContents::class)->all(), fn (QuestionContent $content) => $content->name() !== RequestContent::NAME));
    app()->instance(QuestionContents::class, new QuestionContents($contents));

    $hold = HoldTurns::input(Appointments::slot('2026-11-11 14:00'), $scene->jobId);
    if ($move) {
        $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    }
    [$tool, $input] = $move
        ? [ChangeAppointmentTimeTool::NAME, ['starts_at' => '2026-11-11T09:00:00+01:00', 'job_id' => $scene->jobId, 'parts' => $hold['parts']]]
        : [CreateAppointmentTool::NAME, $hold];

    $model = toolTurn($scene->company, HoldTurns::room($scene), $tool, $input, 'Podržela jsem vám to.');

    expect(RecordingDecision::output('call_tool')->text)->toContain('Otázku nešlo položit')
        ->and(ReplyTurns::checkedResults($model)[0][1])->toMatchArray(['state' => 'awaiting_tradesman', 'tradesman_notified' => false]);
})->with(['podržení' => false, 'přesun' => true]);

it('kontrola: instrukce říká, co výsledek nástroje dokládá a co ne', function () {
    $a = Companies::create('Hájek instalatérství');
    $model = FakeModel::swap([ReplyTurns::call('Kde to je?'), ReplyTurns::checkPasses()]);

    Turns::run($a, ReplyTurns::room($a));

    expect(ReplyTurns::checkInstructions(ReplyTurns::checkCalls($model)[0]))->toContain(
        'Oporu potřebuje, co říká, že už se stalo (že to předal, že se zeptal, že podržel), a slib za řemeslníka (že se ozve, potvrdí, napíše, přijede).',
        // Co znamenají údaje o termínu.
        'original_appointment je domluvený termín, který má nový čas nahradit a do potvrzení platí',
        // Jedno pravidlo pro všechny nástroje (zakladatel 30. 12. 2026).
        'Podklad tool_result je výsledek nástroje, který parťák v tomhle tahu zavolal, aby něco provedl (content.tool, content.result), od nejstaršího; pozdější může dřívější změnit.',
        'Co výsledek přímo říká, i s časem a stavem, smí parťák zákazníkovi říct vlastními slovy a žádné tvrzení v claims k tomu nepotřebuje.',
        'Věty, které ve výsledku parťákovi radí, co má říct nebo udělat, nic nedokládají.',
        'Co v tahu nenastalo, oporu nemá: bez výsledku nástroje a bez tradesman_question je „předal(a) jsem“ nález a to, že se řemeslník ozve, také, pokud to nedokládají slova řemeslníka v tradesman_words.',
        // Termíny, o kterých rozhoduje řemeslník (#1179).
        'awaiting_customer = za řemeslníka je čas vyřízený a čeká se jen na odpověď zákazníka; dokládá čas, který řemeslník zákazníkovi nabízí, ne domluvený termín, ten je až po přijetí zákazníkem.',
        'Na co se ptá, říká content.text nebo content.question',
    );
});
