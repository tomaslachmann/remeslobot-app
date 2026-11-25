<?php

use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\DeviceInfo;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

uses(CleanDatabase::class);

/*
 * Zástupný endpoint idempotenčního klíče na zápisech z mobilu (#414): údaje firmy. Telefon po
 * výpadku uprostřed požadavku pošle tentýž požadavek znovu se stejným klíčem, zatímco první ještě
 * běží. Každý požadavek je samostatný proces aplikace přes HTTP kernel.
 */

const COMPANY_DETAILS_API_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'company_details_api_test'");
    $request = Illuminate\Http\Request::create("/api/companies/{$argv[1]}/details", 'PUT', server: [
        'HTTP_AUTHORIZATION' => 'Bearer '.$argv[2], 'HTTP_IDEMPOTENCY_KEY' => $argv[3],
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
    ], content: json_encode(['name' => 'Jan Souběžný', 'vat_payer' => false, 'registry_entry' => null, 'version' => (int) $argv[4]]));
    $response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
    echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode((string) $response->getContent(), true)]);
    PHP;

/**
 * Pošle tentýž požadavek dvakrát souběžně: firmu drží zamčenou, dokud oba nečekají na zámek
 * (řádek firmy nebo klíč požadavku), pak ji pustí. Vrátí stav a tělo každé odpovědi.
 *
 * @return list<array{status: int, body: array<string, mixed>}>
 */
function concurrentDetailsRetries(string $companyId, string $token, string $key, int $version): array
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];
    try {
        $owner->select('select id from companies where id = ? for update', [$companyId]);
        for ($phone = 0; $phone < 2; $phone++) {
            $processes[] = AppProcess::start(COMPANY_DETAILS_API_SCRIPT, [$companyId, $token, $key, (string) $version], ['APP_RUNNING_IN_CONSOLE' => 'false']);
        }
        AppProcess::waitUntilBlocked('company_details_api_test', count($processes), $processes);
    } finally {
        $owner->rollBack();
    }

    $responses = [];
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
        $responses[] = json_decode($process->getOutput(), true);
    }

    return $responses;
}

it('týž telefon pošle údaje firmy znovu se stejným klíčem, dokud první běží: zapíšou se jednou a oba dostanou totéž', function () {
    $company = Companies::create('Hájek podlahy');
    $user = Companies::user();
    Companies::addMember($company, $user);
    $token = UserContext::run($user->id, fn () => app(AccessTokens::class)->issue($user->id, new DeviceInfo((string) Str::uuid7(), 'ios')));
    $owner = DB::connection(Connections::OWNER);
    $version = (int) $owner->table('companies')->where('id', $company->id)->value('version');

    $responses = concurrentDetailsRetries($company->id, $token, (string) Str::uuid7(), $version);

    expect(array_column($responses, 'status'))->toBe([200, 200])
        ->and($responses[1]['body'])->toBe($responses[0]['body'])
        ->and($responses[0]['body'])->toMatchArray(['name' => 'Jan Souběžný', 'source' => 'manual', 'version' => $version + 1])
        ->and($owner->table('companies')->where('id', $company->id)->value('version'))->toBe($version + 1)
        ->and($owner->table('domain_events')->where('aggregate_id', $company->id)->where('type', 'company.details_confirmed')->count())->toBe(1)
        ->and($owner->table('action_invocations')->where('command_type', ConfirmCompanyDetails::class)->where('outcome', 'ok')->count())->toBe(1);
});
