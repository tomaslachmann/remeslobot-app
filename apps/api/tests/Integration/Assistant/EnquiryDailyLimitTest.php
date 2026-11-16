<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Rooms\ReceivedMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Strop poptávek od zákazníka (#235, zakladatel 16. 11. 2026: „3 za den (Recommended)“): jednomu zákazníkovi
 * vzniknou z rozhovoru nejvýš 3 poptávky za den firmy; nad stropem akce `OpenEnquiry` poptávku nezaloží a Bára
 * dostane ve výsledku nástroje, ať věc předá řemeslníkovi. Přes šev tahu s fake modelem; předem založené poptávky
 * jdou stejnou akcí jako z nástroje.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
});

afterEach(fn () => Turns::repairInserts());

const LIMIT_PHONE = '+420777123456';

function limitMessage(Company $company, string $phone = LIMIT_PHONE): ReceivedMessage
{
    return Rooms::sms($company, $phone, 'Dobrý den, potřeboval bych ještě jednu práci.');
}

/** `$count` poptávek zákazníka zprávy `$message` z rozhovoru, mimo tah. */
function limitEnquiries(Company $company, ReceivedMessage $message, int $count): void
{
    foreach (range(1, $count) as $i) {
        $result = app(Actions::class)->run(Actor::assistant($company->id), new OpenEnquiry((string) $message->senderPersonId, "Práce {$i}", 'sms', (string) $message->roomId, 'seed'), 'test:enquiry:'.Str::uuid7());
        expect($result->ok())->toBeTrue();
    }
}

/** Tah, ve kterém model zavolá `create_enquiry` `$calls`krát za sebou (`call_1` …). */
function limitTurn(Company $company, ReceivedMessage $message, int $calls): void
{
    FakeModel::swap([
        ...array_map(fn (int $i) => Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => "Nová práce {$i}"], id: "call_{$i}"), range(1, $calls)),
        Reply::withText('Vyřídím.'),
        ReplyTurns::forcedFails(),
    ]);
    Turns::run($company, (string) $message->roomId);
}

/** @return list<string> výsledky akcí `OpenEnquiry` firmy v pořadí */
function limitOutcomes(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('command_type', OpenEnquiry::class)->orderBy('created_at')->orderBy('id')
        ->get()->map(fn (object $row) => $row->outcome.($row->outcome === 'ok' ? '' : ':'.json_decode((string) $row->result, true)['code']))->all());
}

function limitJobs(Company $company): int
{
    return CompanyContext::run($company->id, fn () => DB::table('jobs')->count());
}

it('zákazník chce pět poptávek: vzniknou tři, další dvě volání odmítne strop a Bára dostane, ať věc předá', function () {
    $a = Companies::create('Hájek instalatérství');

    limitTurn($a, limitMessage($a), 5);

    expect(limitJobs($a))->toBe(OpenEnquiry::PER_DAY)
        ->and(limitOutcomes($a))->toBe(['ok', 'ok', 'ok', 'rejected:enquiry_daily_limit', 'rejected:enquiry_daily_limit'])
        ->and(RecordingDecision::output('call_4')->isError)->toBeTrue()
        ->and(RecordingDecision::output('call_4')->text)->toBe('Poptávku nešlo založit: '.OpenEnquiry::LIMIT_REASON);
});

it('strop platí přes tahy téhož zákazníka za celý den', function () {
    $a = Companies::create('Hájek instalatérství');
    $message = limitMessage($a);
    limitEnquiries($a, $message, OpenEnquiry::PER_DAY);

    limitTurn($a, limitMessage($a), 1);

    expect(limitJobs($a))->toBe(OpenEnquiry::PER_DAY)
        ->and(RecordingDecision::output('call_1')->text)->toBe('Poptávku nešlo založit: '.OpenEnquiry::LIMIT_REASON);
});

it('včerejší poptávky, ruční zakázky ani poptávky jiného zákazníka se do stropu nepočítají', function () {
    $a = Companies::create('Hájek instalatérství');
    $message = limitMessage($a);
    $this->travel(-1)->days();
    limitEnquiries($a, $message, OpenEnquiry::PER_DAY);
    $this->travelBack();
    foreach (range(1, OpenEnquiry::PER_DAY) as $i) {
        app(Actions::class)->run(Actor::system($a->id), new CreateJob((string) $message->senderPersonId, "Ruční zakázka {$i}"), 'test:manual:'.Str::uuid7());
    }
    limitEnquiries($a, limitMessage($a, '+420602111222'), OpenEnquiry::PER_DAY);

    limitTurn($a, limitMessage($a), 1);

    expect(limitJobs($a))->toBe(3 * OpenEnquiry::PER_DAY + 1)
        ->and(RecordingDecision::output('call_1')->isError)->toBeFalse();
});
