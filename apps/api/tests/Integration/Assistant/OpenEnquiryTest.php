<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * `open_enquiry(title)` (#445, zakladatel 4. 11. 2026: „Ano, z každé nové žádosti“): zákazník chce
 * novou práci, parťák založí poptávku akcí `OpenEnquiry` i bez termínu a řemeslník o ní hned dostane
 * zprávu k subjektu tahu. Zákazník a zdroj jsou z tahu, nikdy argument modelu. Ke které zakázce
 * žádost patří, posuzuje model; to měří eval (`customer-new-work-enquiry`, `customer-existing-job-no-enquiry`).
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

/** Tah zákazníka z SMS od `$from`, ve kterém model zavolá `open_enquiry` se vstupem `$input`. */
function enquiryTurn(Company $company, ?string $from, array $input): array
{
    $message = Rooms::sms($company, $from, 'Dobrý den, potřeboval bych vyměnit baterii v koupelně.');
    $model = FakeModel::swap([Reply::withToolCall(OpenEnquiryTool::NAME, $input, id: 'call_enquiry'), Reply::withText('Vyřídím.')]);
    Turns::run($company, (string) $message->roomId);

    return [$message, $model];
}

it('nová práce: poptávka zákazníka místnosti ze zdroje zprávy a zpráva řemeslníkovi k subjektu tahu', function () {
    $a = Companies::create('Hájek instalatérství');
    Rooms::sms($a, '+420602111222', 'Jiný zákazník.');

    [$message, $model] = enquiryTurn($a, '+420777123456', ['title' => 'Výměna baterie v koupelně']);
    [$job] = enquiryJobs($a);

    expect(enquiryJobs($a))->toHaveCount(1)
        ->and($job)->toMatchArray(['customer_person_id' => $message->senderPersonId, 'title' => 'Výměna baterie v koupelně', 'status' => 'enquiry', 'source_channel' => 'sms'])
        ->and(enquiryNotices($a))->toBe([[
            'text' => 'Zákazník chce novou práci, založila jsem poptávku: Výměna baterie v koupelně.',
            'subject' => RoomSubject::NAME.":{$message->roomId}",
            'tool_call_id' => 'call_enquiry',
        ]])
        ->and($model->prompts()[1]->messages[2])->toEqual(Turns::toolResults(4, new ToolResult('call_enquiry', OpenEnquiryTool::created($job['id']))));
});

it('místnost bez známého zákazníka poptávku nezaloží a řemeslník žádnou zprávu nedostane', function () {
    $a = Companies::create('Hájek instalatérství');

    [, $model] = enquiryTurn($a, null, ['title' => 'Výměna baterie v koupelně']);

    expect(enquiryJobs($a))->toBe([])
        ->and(enquiryNotices($a))->toBe([])
        ->and($model->prompts()[1]->messages[2])->toEqual(Turns::toolResults(4, new ToolResult('call_enquiry', OpenEnquiryTool::NO_CUSTOMER, isError: true)));
});

it('poptávka bez názvu nevznikne a řemeslník žádnou zprávu nedostane', function () {
    $a = Companies::create('Hájek instalatérství');

    enquiryTurn($a, '+420777123456', ['title' => '   ']);

    expect(enquiryJobs($a))->toBe([])
        ->and(enquiryNotices($a))->toBe([]);
});
