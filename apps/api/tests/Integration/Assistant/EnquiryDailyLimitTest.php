<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Rooms\ReceivedMessage;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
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
 * jdou stejnou akcí jako z nástroje. Zákazník s otevřenou zakázkou dostane další poptávku jen jako jinou práci
 * (`separate_job`, #1188), proto ho tu model posílá u každého volání.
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

/** Jedna poptávka zákazníka zprávy `$message` z rozhovoru, mimo tah. */
function limitOpen(Company $company, ReceivedMessage $message, string $title = 'Práce'): Result
{
    return app(Actions::class)->run(Actor::assistant($company->id), new OpenEnquiry((string) $message->senderPersonId, $title, 'sms', (string) $message->roomId, 'seed'), 'test:enquiry:'.Str::uuid7());
}

/** `$count` poptávek zákazníka zprávy `$message` z rozhovoru, mimo tah. */
function limitEnquiries(Company $company, ReceivedMessage $message, int $count): void
{
    foreach (range(1, $count) as $i) {
        expect(limitOpen($company, $message, "Práce {$i}")->ok())->toBeTrue();
    }
}

/** Tah, ve kterém model zavolá `create_enquiry` `$calls`krát za sebou (`call_1` …). */
function limitTurn(Company $company, ReceivedMessage $message, int $calls): void
{
    FakeModel::swap([
        ...array_map(fn (int $i) => Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => "Nová práce {$i}", 'separate_job' => true], id: "call_{$i}"), range(1, $calls)),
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

// Den firmy není den UTC (review #1127, S3): v 00:30 pražského času je v UTC ještě včera, den změny času má 25 hodin.
it('strop poptávek počítá den firmy v jejím pásmu, ne den UTC', function (string $now, string $inside, string $outside, string $next) {
    $zone = 'Europe/Prague';
    $this->travelTo(CarbonImmutable::parse($outside, $zone));
    $a = Companies::create('Hájek instalatérství');
    $message = limitMessage($a);
    limitEnquiries($a, $message, OpenEnquiry::PER_DAY);
    // Poptávky od další půlnoci firmy patří do dalšího dne (konec dne je výlučný).
    $this->travelTo(CarbonImmutable::parse($next, $zone));
    limitEnquiries($a, $message, OpenEnquiry::PER_DAY);
    $this->travelTo(CarbonImmutable::parse($inside, $zone));
    limitEnquiries($a, $message, OpenEnquiry::PER_DAY - 1);
    $this->travelTo(CarbonImmutable::parse($now, $zone));

    $last = limitOpen($a, $message);
    $over = limitOpen($a, $message);

    expect($last->ok())->toBeTrue()
        ->and($over->rejectionCode('none'))->toBe(OpenEnquiry::LIMIT_REACHED)
        ->and(limitJobs($a))->toBe(3 * OpenEnquiry::PER_DAY);
})->with([
    'v 00:30, kdy je v UTC ještě včera' => ['2026-11-17 00:30', '2026-11-17 00:00', '2026-11-16 23:59:59', '2026-11-18 00:00'],
    'den změny času má 25 hodin' => ['2026-10-25 23:30', '2026-10-25 00:10', '2026-10-24 23:50', '2026-10-26 00:00'],
]);

// Zámek stropu (review #1127, L3): souběžné založení pro téhož zákazníka počká a spočítá i poptávku, která mezitím vznikla.
it('poptávka čeká na zámek zákazníka a po jeho uvolnění spočítá i poptávku, která mezitím vznikla', function () {
    $a = Companies::create('Hájek instalatérství');
    $message = limitMessage($a);
    $person = (string) $message->senderPersonId;
    limitEnquiries($a, $message, OpenEnquiry::PER_DAY - 1);
    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('enquiry_daily_limit', "{$a->id}:{$person}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    try {
        $process = AppProcess::start(<<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'enquiry_limit_lock_test'");
            $result = app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::assistant($argv[1]),
                new App\Domain\Jobs\Actions\OpenEnquiry($argv[2], 'Souběžná práce', 'sms', $argv[3], 'seed'),
                'test-enquiry-limit-lock',
            );
            echo $result->ok() ? 'ok' : $result->rejectionCode('none');
            PHP, [$a->id, $person, (string) $message->roomId]);
        AppProcess::waitUntilBlocked('enquiry_limit_lock_test', 1, [$process]);
        // Poslední poptávka pod stropem vznikne, dokud souběžná čeká na zámek (zakázka ze zdroje kanálu se počítá).
        expect(app(Actions::class)->run(Actor::system($a->id), new CreateJob($person, 'Mezitím', sourceChannel: 'sms'), 'test:meanwhile')->ok())->toBeTrue();
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    $process->wait();

    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(trim($process->getOutput()))->toBe(OpenEnquiry::LIMIT_REACHED)
        ->and(limitJobs($a))->toBe(OpenEnquiry::PER_DAY);
});
