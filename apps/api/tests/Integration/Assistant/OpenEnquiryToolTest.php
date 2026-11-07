<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * `open_enquiry(title)` (#445, zakladatel 4. 11. 2026: „Ano, z každé nové žádosti“): zákazník chce
 * novou práci a žádná otevřená zakázka k ní nepatří, parťák založí poptávku i bez podržení termínu
 * touž akcí `OpenEnquiry` jako podržení. Zákazník a zdroj jsou z tahu, model dává jen název;
 * řemeslník poptávku vidí hned, protože tah končí předáním a krok nástroje odkazuje na akci.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
});

afterEach(fn () => Turns::repairInserts());

/**
 * Zakázky firmy od nejstarší.
 *
 * @return list<Job>
 */
function enquiryJobs(Company $company): array
{
    return CompanyContext::run($company->id, fn () => array_values(Job::query()->orderBy('created_at')->orderBy('id')->get()->all()));
}

/** Tah zákazníka z místnosti `$room`, ve kterém model zavolá `open_enquiry` s názvem `$title`. */
function enquiryTurn(Company $company, string $room, string $title): FakeModel
{
    $model = FakeModel::swap([Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => $title], id: 'call_enquiry'), Reply::withText('Předám to.')]);
    Turns::run($company, $room);

    return $model;
}

it('založí poptávku zákazníka tahu s kanálem vstupu a názvem z modelu; řemeslník dostane předání a krok s akcí', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Chtěla bych ještě vyměnit baterii v koupelně.')->roomId;

    enquiryTurn($a, $room, '  Výměna baterie v koupelně ');
    [$job] = enquiryJobs($a);
    $result = RecordingDecision::output('call_enquiry');
    $step = CompanyContext::run($a->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_call_id', 'call_enquiry')->sole());
    $invocation = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('id', $step->action_invocation_id)->value('command_type'));

    expect(enquiryJobs($a))->toHaveCount(1)
        ->and([$job->customer_person_id, $job->title, $job->status->value, $job->source_channel])
        ->toBe([CompanyContext::run($a->id, fn () => RoomCustomer::of($room)), 'Výměna baterie v koupelně', 'enquiry', 'sms'])
        ->and($result->isError)->toBeFalse()
        ->and($result->text)->toBe(sprintf(OpenEnquiryTool::OPENED, 'Výměna baterie v koupelně', $job->id))
        ->and($invocation)->toBe(OpenEnquiry::class)
        ->and(Turns::handoffs($a))->toHaveCount(1);
});

it('poptávka je otevřená zakázka zákazníka: další žádost v témž rozhovoru ji najde v open_jobs', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Chtěla bych ještě vyměnit baterii v koupelně.')->roomId;
    enquiryTurn($a, $room, 'Výměna baterie v koupelně');

    FakeModel::swap([Reply::withToolCall('open_jobs', [], id: 'call_jobs'), Reply::withText('Předám to.')]);
    Rooms::sms($a, '+420777123456', 'A k té baterii, stačí vám fotka?');
    Turns::run($a, $room);

    expect(RecordingDecision::output('call_jobs')->text)->toContain(enquiryJobs($a)[0]->id)
        ->and(enquiryJobs($a))->toHaveCount(1);
});

it('obnovený tah po pádu před výsledkem nástroje druhou poptávku nezaloží', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Chtěla bych ještě vyměnit baterii v koupelně.')->roomId;
    FakeModel::swap([Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Výměna baterie'], id: 'call_enquiry'), Reply::withText('Předám to.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($a, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    RecordingDecision::forget();
    Turns::run($a, $room);

    expect(enquiryJobs($a))->toHaveCount(1)
        ->and(RecordingDecision::output('call_enquiry')->text)->toBe(sprintf(OpenEnquiryTool::OPENED, 'Výměna baterie', enquiryJobs($a)[0]->id));
});

it('místnost bez člověka poptávku nedostane: nic se nezaloží a řemeslník dostane předání', function () {
    $a = Companies::create('Hájek instalatérství');
    // SMS bez čísla: místnost bez člověka.
    $room = (string) Rooms::sms($a, null, 'Chtěl bych novou koupelnu.')->roomId;

    enquiryTurn($a, $room, 'Nová koupelna');

    expect(RecordingDecision::output('call_enquiry')->text)->toBe(OpenEnquiryTool::NO_CUSTOMER)
        ->and(RecordingDecision::output('call_enquiry')->isError)->toBeTrue()
        ->and(enquiryJobs($a))->toBe([])
        ->and(Turns::handoffs($a))->toHaveCount(1);
});

it('prázdný název odmítne akce založení; nic se nezaloží a model dostane důvod', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Chtěla bych ještě něco opravit.')->roomId;

    enquiryTurn($a, $room, '   ');

    expect(RecordingDecision::output('call_enquiry')->text)->toBe('Poptávku nešlo založit: Zakázka musí mít název do 255 znaků.')
        ->and(RecordingDecision::output('call_enquiry')->isError)->toBeTrue()
        ->and(enquiryJobs($a))->toBe([]);
});
