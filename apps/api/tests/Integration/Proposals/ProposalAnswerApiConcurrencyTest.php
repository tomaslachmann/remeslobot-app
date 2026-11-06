<?php

use App\Domain\Users\AccessTokens;
use App\Domain\Users\DeviceInfo;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

uses(CleanDatabase::class);

beforeEach(fn () => Proposals::registerTestModules());

/*
 * Odpověď na návrh přes API (#170) ze dvou souběžných požadavků, každý v samostatném procesu
 * aplikace přes HTTP kernel: dva telefony s vlastními klíči, nebo týž telefon, který po výpadku
 * uprostřed požadavku pošle odpověď znovu se stejným klíčem, zatímco první ještě běží.
 */

const PROPOSAL_ANSWER_API_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'proposal_answer_api_test'");
    $request = Illuminate\Http\Request::create("/api/companies/{$argv[1]}/proposals/{$argv[2]}/answer", 'POST', server: [
        'HTTP_AUTHORIZATION' => 'Bearer '.$argv[3], 'HTTP_IDEMPOTENCY_KEY' => $argv[4],
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], content: json_encode(['answer' => ['decision' => $argv[5]]]));
    $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
    echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)]);
    PHP;

/** Token telefonu člena firmy, vydaný jako při přihlášení. */
function proposalApiToken(string $userId): string
{
    return UserContext::run($userId, fn () => app(AccessTokens::class)->issue($userId, new DeviceInfo((string) Str::uuid7(), 'ios')));
}

/**
 * Pošle odpovědi souběžně: návrh drží zamčený, dokud všechny požadavky nečekají na zámek
 * (řádek návrhu nebo klíč požadavku), pak ho pustí. Vrátí stav a tělo každé odpovědi.
 *
 * @param  list<array{token: string, key: string, decision: string}>  $phones
 * @return list<array{status: int, body: array<string, mixed>}>
 */
function concurrentProposalAnswers(string $companyId, string $proposalId, array $phones): array
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $owner->select('select id from proposals where id = ? for update', [$proposalId]);
        foreach ($phones as $phone) {
            $processes[] = AppProcess::start(PROPOSAL_ANSWER_API_SCRIPT, [$companyId, $proposalId, $phone['token'], $phone['key'], $phone['decision']], ['APP_RUNNING_IN_CONSOLE' => 'false']);
        }
        AppProcess::waitUntilBlocked('proposal_answer_api_test', count($phones), $processes);
    } finally {
        $owner->rollBack();
    }

    $responses = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $responses[] = json_decode($process->getOutput(), true);
    }
    usort($responses, fn (array $a, array $b) => $a['status'] <=> $b['status']);

    return $responses;
}

/** Kolik rozhodnutí návrh dostal: události `proposal.answered` a úspěšné příkazy odpovědi. */
function proposalAnswerApiDecisions(string $proposalId): array
{
    $owner = DB::connection(Connections::OWNER);

    return [
        'events' => $owner->table('domain_events')->where('aggregate_id', $proposalId)->where('type', 'proposal.answered')->count(),
        'invocations' => $owner->table('action_invocations')->where('command_type', 'App\Domain\Proposals\Actions\AnswerProposal')->where('outcome', 'ok')->count(),
        'version' => $owner->table('proposals')->where('id', $proposalId)->value('version'),
    ];
}

it('dva telefony odpoví zároveň: první vyhraje, druhý dostane „už vyřízeno“', function () {
    [$company] = Companies::two();
    $approval = Proposals::approval($company, Proposals::room($company));
    $phones = array_map(fn (string $decision) => [
        'token' => proposalApiToken(Proposals::tradesman($company)), 'key' => (string) Str::uuid7(), 'decision' => $decision,
    ], ['approve', 'decline']);

    $responses = concurrentProposalAnswers($company->id, $approval, $phones);

    expect(array_column($responses, 'status'))->toBe([200, 422])
        ->and($responses[0]['body'])->toBe(['proposal_id' => $approval, 'status' => 'answered'])
        ->and($responses[1]['body'])->toBe(['code' => 'already_decided', 'message' => 'Už vyřízeno.'])
        ->and(proposalAnswerApiDecisions($approval))->toBe(['events' => 1, 'invocations' => 1, 'version' => 2]);
});

it('týž telefon pošle odpověď znovu se stejným klíčem, dokud první běží: rozhodne se jednou a oba dostanou totéž', function () {
    [$company] = Companies::two();
    $approval = Proposals::approval($company, Proposals::room($company));
    $phone = ['token' => proposalApiToken(Proposals::tradesman($company)), 'key' => (string) Str::uuid7(), 'decision' => 'approve'];

    $responses = concurrentProposalAnswers($company->id, $approval, [$phone, $phone]);

    expect(array_column($responses, 'status'))->toBe([200, 200])
        ->and($responses[1]['body'])->toBe($responses[0]['body'])
        ->and($responses[0]['body'])->toBe(['proposal_id' => $approval, 'status' => 'answered'])
        ->and(proposalAnswerApiDecisions($approval))->toBe(['events' => 1, 'invocations' => 1, 'version' => 2]);
});
