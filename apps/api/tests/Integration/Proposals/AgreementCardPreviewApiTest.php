<?php

use App\Domain\Proposals\Commands\AgreeRules\AgreeRulesCommand;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Náhled karty dohod, jak se na něj ptá telefon (#2538): po výběru a odpovědích, které ještě neodeslal. Nic nezapíše a
 * odpověď s jeho otiskem projde.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    Proposals::registerTestModules();
    ['token' => $this->token, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::create('Hájek podlahy');
    Companies::addMember($this->company, $user);
    $scene = Appointments::scene($this->company, workerId: $user->id);
    $room = CompanyContext::run($this->company->id, fn (): string => (string) DB::table('rooms')->value('id'));
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'act']));
    $part = fn (string $kind, array $params): array => ['kind' => $kind, 'params' => $params, 'sentence' => 'Věta.', 'scope_type' => 'company'];
    $this->card = Proposals::approval($this->company, $room, ['type' => AgreeRulesCommand::NAME, 'input' => ['parts' => [
        $part('notify', ['mode' => 'log', 'about' => 'appointments']),
        $part('never_initiate', ['forbids' => true, 'topic' => 'messages']),
    ]]], text: null);
    $this->preview = fn (string $query = '', ?string $card = null, ?string $company = null): TestResponse => $this->withToken($this->token)
        ->getJson('/api/companies/'.($company ?? $this->company->id).'/proposals/'.($card ?? $this->card).'/preview'.($query === '' ? '' : "?{$query}"));
    $this->rules = fn (): int => Rules::count($this->company);
});

it('náhled vrátí kartu po výběru, drží kontrakt, nic nezapíše a odpověď s jeho otiskem projde', function () {
    $listed = array_find($this->withToken($this->token)->getJson("/api/companies/{$this->company->id}/proposals")->assertOk()->json('proposals'), fn (array $shown): bool => $shown['id'] === $this->card);
    $before = ($this->rules)();

    $all = ($this->preview)()->assertOk();
    ApiContract::matches($all, 'GET', '/companies/{company}/proposals/{proposal}/preview');
    expect($all->json())->toBe($listed['agreements'])->and($all->json('parts'))->toHaveCount(2);

    $some = ($this->preview)('parts=0')->assertOk();
    expect($some->json('basis'))->not->toBe($all->json('basis'))->and($some->json('crossings'))->toBe([])->and(($this->rules)())->toBe($before);

    $this->withToken($this->token)->postJson("/api/companies/{$this->company->id}/proposals/{$this->card}/answer", ['answer' => ['decision' => 'approve', 'parts' => [0], 'basis' => $some->json('basis')]], IdempotencyKey::header())->assertOk();
    // Vyřízená karta už náhled nemá.
    ($this->preview)()->assertNotFound();
});

it('odpověď na otázku je v náhledu vidět; na zmizelou dvojici se zahodí', function () {
    $asked = ($this->preview)()->json('crossings');
    expect($asked)->not->toBe([])->and(array_column($asked, 'decision'))->each->toBeNull();
    $pair = implode(':', $asked[0]['between']);

    foreach (['act', 'ask'] as $decision) {
        expect(($this->preview)("{$decision}={$pair}")->assertOk()->json('crossings.0'))->toBe([...$asked[0], 'decision' => $decision]);
    }
    expect(($this->preview)("parts=0&act={$pair}")->assertOk()->json('crossings'))->toBe([]);
});

it('neplatný výběr odmítne; karta bez dohod a karta cizí firmy nejsou', function () {
    foreach (['parts=a', 'parts=0,', 'act=0', 'act=0:', 'ask=0:1;drop'] as $query) {
        ($this->preview)($query)->assertUnprocessable();
    }
    $other = Companies::create('Cizí firma');
    $message = Proposals::approval($this->company, CompanyContext::run($this->company->id, fn (): string => (string) DB::table('rooms')->value('id')), text: 'Karta bez dohod.');

    ($this->preview)(card: $message)->assertUnprocessable()->assertJsonPath('code', 'rule_crossing_changed');
    expect(($this->preview)(company: $other->id)->status())->toBeIn([403, 404]);
});
