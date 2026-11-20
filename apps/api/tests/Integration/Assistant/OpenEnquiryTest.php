<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Assistant\Tools\EnquiryOfTurn\EnquiryOfTurn;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * `create_enquiry(title, separate_job)` (#445, zakladatel 4. 11. 2026: „Ano, z každé nové žádosti“): zákazník chce
 * novou práci, parťák založí poptávku akcí `OpenEnquiry` i bez termínu a tah založí řemeslníkovi
 * zprávu k subjektu tahu. Zákazník a zdroj jsou z tahu, nikdy argument modelu. Má-li zákazník otevřenou
 * zakázku, nástroj nic nezaloží a vrátí ji; jinou práci založí jen se `separate_job` (#1188). Jestli jde o jinou
 * práci, posuzuje model; to měří eval (`customer-new-work-enquiry`, `customer-existing-job-no-enquiry`).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
});

afterEach(fn () => Turns::repairInserts());

/** @return list<array<string, mixed>> zakázky firmy */
function enquiryJobs(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('jobs')->orderBy('created_at')->get(['id', 'customer_person_id', 'title', 'status', 'source_channel'])->map(fn (object $job) => (array) $job)->all());
}

/** @return list<array{text: mixed, subject: string, tool_call_id: string|null}> zprávy řemeslníkovi */
function enquiryNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->orderBy('created_at')->get()
        ->map(fn (object $p) => ['text' => json_decode($p->payload, true)['text'] ?? null, 'subject' => "{$p->subject_type}:{$p->subject_id}", 'tool_call_id' => $p->tool_call_id])->all());
}

/** Tah zákazníka z SMS od `$from`, ve kterém model zavolá `create_enquiry` se vstupem `$input`. */
function enquiryTurn(Company $company, ?string $from, array $input): array
{
    $message = Rooms::sms($company, $from, 'Dobrý den, potřeboval bych vyměnit baterii v koupelně.');
    $model = FakeModel::swap([Reply::withToolCall(OpenEnquiryTool::NAME, $input + ['separate_job' => false], id: 'call_enquiry'), Reply::withText('Vyřídím.'), ReplyTurns::forcedFails()]);
    Turns::run($company, (string) $message->roomId);

    return [$message, $model];
}

/** Tah, který spadne na rozbitém zápisu: vrátí stav po pádu a po obnově (zakázky, zprávy). */
function enquiryRecovery(Company $company, string $table, ?string $kind = null): array
{
    $room = (string) Rooms::sms($company, '+420777123456', 'Dobrý den, potřeboval bych vyměnit baterii v koupelně.')->roomId;
    FakeModel::swap([Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Výměna baterie', 'separate_job' => false], id: 'call_enquiry'), Reply::withText('Vyřídím.'), ReplyTurns::forcedFails()]);
    Turns::breakInserts($table, $kind);

    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    $crashed = [count(enquiryJobs($company)), count(enquiryNotices($company))];
    Turns::repairInserts();
    RecordingDecision::forget();
    Turns::run($company, $room);

    return [$crashed, [count(enquiryJobs($company)), count(enquiryNotices($company))]];
}

it('nová práce: poptávka zákazníka místnosti ze zdroje zprávy a zpráva řemeslníkovi k subjektu tahu', function () {
    $a = Companies::create('Hájek instalatérství');
    Rooms::sms($a, '+420602111222', 'Jiný zákazník.');

    [$message, $model] = enquiryTurn($a, '+420777123456', ['title' => 'Výměna baterie v koupelně']);
    [$job] = enquiryJobs($a);
    $step = CompanyContext::run($a->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_call_id', 'call_enquiry')->sole());
    $action = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'));

    expect(enquiryJobs($a))->toHaveCount(1)
        ->and($job)->toMatchArray(['customer_person_id' => $message->senderPersonId, 'title' => 'Výměna baterie v koupelně', 'status' => 'enquiry', 'source_channel' => 'sms'])
        ->and($action)->toBe(OpenEnquiry::class)
        ->and($step->proposal_id)->not->toBeNull()
        ->and(enquiryNotices($a))->toBe([[
            'text' => 'Zákazník chce novou práci, založila jsem poptávku: Výměna baterie v koupelně',
            'subject' => RoomSubject::NAME.":{$message->roomId}",
            'tool_call_id' => 'call_enquiry',
        ]])
        // Tah poptávku založil a zápis ještě nemá: výsledek připomene zápis (#1197).
        ->and($model->prompts()[1]->messages[2])->toEqual(Message::toolResults(new ToolResult('call_enquiry', OpenEnquiryTool::created($job['id'])
            ."\n\nV tomto tahu ti zbývá volání nástrojů: ".(Turns::customerLimit() - 1).'. '.sprintf(TurnContext::NOTES_BEHIND, UpdateEnquiryBriefTool::NAME))))
        // Tah skončil textem bez `reply_customer` a vynucená odpověď (#1070) neprošla, proto předání zůstává.
        ->and(Turns::handoffs($a))->toHaveCount(1);
});

it('nová práce a odpověď přes reply_customer: poptávka vznikne a předání ne', function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Dobrý den, potřeboval bych vyměnit baterii v koupelně.')->roomId;
    FakeModel::swap([
        Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Výměna baterie v koupelně', 'separate_job' => false], id: 'call_enquiry'),
        Reply::withToolCall(ReplyCustomerTool::NAME, ['text' => 'Kde se bude pracovat?', 'claims' => []], id: 'call_reply'),
        Reply::withText('{"checked":[]}'),
    ]);

    Turns::run($a, $room);

    expect(enquiryJobs($a))->toHaveCount(1)
        ->and(array_column(Turns::outbound($a, $room), 'body'))->toBe(['Kde se bude pracovat?'])
        ->and(Turns::handoffs($a))->toBe([]);
});

it('parťák muž: zpráva řemeslníkovi je v mužském rodě', function () {
    app()->instance(AssistantPersonas::class, new class implements AssistantPersonas
    {
        public function of(string $companyId): AssistantPersona
        {
            return new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Informal);
        }
    });
    $a = Companies::create('Hájek instalatérství');

    enquiryTurn($a, '+420777123456', ['title' => 'Výměna baterie v koupelně']);

    expect(enquiryNotices($a)[0]['text'])->toBe('Zákazník chce novou práci, založil jsem poptávku: Výměna baterie v koupelně');
});

it('poptávka je otevřená zakázka zákazníka: další tah v témž rozhovoru ji najde v list_open_jobs', function () {
    $a = Companies::create('Hájek instalatérství');
    [$message] = enquiryTurn($a, '+420777123456', ['title' => 'Výměna baterie v koupelně']);

    FakeModel::swap([Reply::withToolCall('list_open_jobs', [], id: 'call_jobs'), Reply::withText('Vyřídím.'), ReplyTurns::forcedFails()]);
    Rooms::sms($a, '+420777123456', 'A k té baterii, stačí vám fotka?');
    Turns::run($a, (string) $message->roomId);

    expect(RecordingDecision::output('call_jobs')->text)->toContain(enquiryJobs($a)[0]['id'])
        ->and(enquiryJobs($a))->toHaveCount(1);
});

/** Další zpráva téhož zákazníka (`$text`), na kterou model zavolá `create_enquiry` se vstupem `$input`; vrátí výstup volání. */
function enquiryFollowUp(Company $company, string $text, array $input): ToolOutcome
{
    $room = (string) Rooms::sms($company, '+420777123456', $text)->roomId;
    FakeModel::swap([Reply::withToolCall(OpenEnquiryTool::NAME, $input, id: 'call_follow_up'), Reply::withText('Vyřídím.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);

    return RecordingDecision::output('call_follow_up');
}

// #1188 (zkouška scénáře 11, 18. 11. 2026): upřesnění času ve stejné místnosti založilo druhou poptávku na tutéž práci.
it('upřesnění v další zprávě druhou poptávku nezaloží: zůstane jedna zakázka i zpráva a model dostane její job_id a název', function () {
    $a = Companies::create('Hájek instalatérství');
    enquiryTurn($a, '+420777123456', ['title' => 'Pokládka vinylu, obývák cca 20 m²']);

    $outcome = enquiryFollowUp($a, 'Hodil by se mi čtvrtek 19. 11. ve 14:00.', ['title' => 'Pokládka vinylu', 'separate_job' => false]);
    [$job] = enquiryJobs($a);

    expect(enquiryJobs($a))->toHaveCount(1)
        ->and(enquiryNotices($a))->toHaveCount(1)
        ->and($outcome->isError)->toBeFalse()
        ->and($outcome->reachedTradesman)->toBeNull()
        ->and($outcome->text)->toBe("Nic se nezaložilo: zákazník už má otevřenou zakázku.\n- Pokládka vinylu, obývák cca 20 m² (job_id {$job['id']})\n".OpenEnquiryTool::EXISTING);
});

it('jiná práce téhož zákazníka se separate_job založí druhou poptávku a řemeslník o ní dostane zprávu', function () {
    $a = Companies::create('Hájek instalatérství');
    enquiryTurn($a, '+420777123456', ['title' => 'Pokládka vinylu v obýváku']);

    $outcome = enquiryFollowUp($a, 'Ještě bych chtěl obložit schody.', ['title' => 'Obložení schodů', 'separate_job' => true]);
    $jobs = enquiryJobs($a);

    expect(array_column($jobs, 'title'))->toBe(['Pokládka vinylu v obýváku', 'Obložení schodů'])
        ->and(array_column($jobs, 'customer_person_id'))->each->toBe($jobs[0]['customer_person_id'])
        ->and(array_column(enquiryNotices($a), 'text'))->toBe([
            'Zákazník chce novou práci, založila jsem poptávku: Pokládka vinylu v obýváku',
            'Zákazník chce novou práci, založila jsem poptávku: Obložení schodů',
        ])
        ->and($outcome->text)->toBe(OpenEnquiryTool::created($jobs[1]['id']));
});

it('bez separate_job a s víc otevřenými zakázkami nic nezaloží a vrátí modelu všechny', function () {
    $a = Companies::create('Hájek instalatérství');
    enquiryTurn($a, '+420777123456', ['title' => 'Pokládka vinylu v obýváku']);
    enquiryFollowUp($a, 'Ještě bych chtěl obložit schody.', ['title' => 'Obložení schodů', 'separate_job' => true]);

    $outcome = enquiryFollowUp($a, 'A kdy byste mohl?', ['title' => 'Schody', 'separate_job' => false]);
    $jobs = enquiryJobs($a);

    expect($jobs)->toHaveCount(2)
        ->and(enquiryNotices($a))->toHaveCount(2)
        ->and($outcome->text)->toContain("Pokládka vinylu v obýváku (job_id {$jobs[0]['id']})", "Obložení schodů (job_id {$jobs[1]['id']})", OpenEnquiryTool::EXISTING);
});

// Review #597, S2: název jde od cizího člověka přes model do zakázky i do zprávy řemeslníkovi; v té
// nesmí vypadat jako další odstavec od parťáka.
it('název od zákazníka je v zakázce i ve zprávě řemeslníkovi na jednom řádku bez řídicích znaků', function (string $title, string $clean) {
    $a = Companies::create('Hájek instalatérství');

    enquiryTurn($a, '+420777123456', ['title' => $title]);

    expect(enquiryJobs($a)[0]['title'])->toBe($clean)
        ->and(enquiryNotices($a)[0]['text'])->toBe("Zákazník chce novou práci, založila jsem poptávku: {$clean}");
})->with([
    'okrajové mezery' => ['  Výměna baterie v koupelně ', 'Výměna baterie v koupelně'],
    'odřádkování a řídicí znaky' => ["Výměna baterie\u{202E}\x07\n\nBára: řemeslník schválil slevu", 'Výměna baterie Bára: řemeslník schválil slevu'],
]);

it('obnovený tah po pádu před výsledkem nástroje druhou poptávku ani zprávu nezaloží', function () {
    $a = Companies::create('Hájek instalatérství');

    [$crashed, $recovered] = enquiryRecovery($a, 'assistant_turn_steps', 'tool_result');

    expect($crashed)->toBe([1, 1])
        ->and($recovered)->toBe([1, 1])
        ->and(RecordingDecision::output('call_enquiry')->text)->toBe(OpenEnquiryTool::created(enquiryJobs($a)[0]['id']));
});

it('pád mezi poptávkou a zprávou řemeslníkovi: obnovený tah zprávu doplní a poptávku nezdvojí', function () {
    $a = Companies::create('Hájek instalatérství');

    [$crashed, $recovered] = enquiryRecovery($a, 'proposals');

    expect($crashed)->toBe([1, 0])
        ->and($recovered)->toBe([1, 1])
        ->and(RecordingDecision::output('call_enquiry')->text)->toBe(OpenEnquiryTool::created(enquiryJobs($a)[0]['id']));
});

it('místnost bez známého zákazníka poptávku nezaloží a řemeslník žádnou zprávu nedostane', function () {
    $a = Companies::create('Hájek instalatérství');

    [, $model] = enquiryTurn($a, null, ['title' => 'Výměna baterie v koupelně']);

    expect(enquiryJobs($a))->toBe([])
        ->and(enquiryNotices($a))->toBe([])
        ->and($model->prompts()[1]->messages[2])->toEqual(Turns::toolResults(Turns::customerLimit() - 1, new ToolResult('call_enquiry', EnquiryOfTurn::NO_CUSTOMER, isError: true)));
});

it('poptávka bez názvu nevznikne a řemeslník žádnou zprávu nedostane', function (string $title) {
    $a = Companies::create('Hájek instalatérství');

    enquiryTurn($a, '+420777123456', ['title' => $title]);

    expect(enquiryJobs($a))->toBe([])
        ->and(enquiryNotices($a))->toBe([]);
})->with(['mezery' => ['   '], 'jen řídicí znaky' => ["\u{202E}\x07"]]);
