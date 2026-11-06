<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Conversation\Actions\MarkSeen;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Proposals;

/*
 * Oddělení Minule (definice hotovo, ADR 0038): firma A s ID firmy B dostane 404, kolega Minule
 * jiného člena nevidí ani neposune a databáze řádek cizího uživatele odmítne sama.
 */

/** Řádky `conversation_reads`, které vidí uživatel `$viewer` ve firmě `$companyId` (RLS firmy i uživatele). */
function visibleReads(string $companyId, string $viewer): int
{
    return UserContext::run($viewer, fn () => CompanyContext::run($companyId, fn () => DB::table('conversation_reads')->count()));
}

/** Vloží Minule mimo modul, jen přes `Actions::run` (příznak akce): zkouší samotnou databázi. */
function rawRead(string $companyId, string $userId, string $contextUserId, int $seq = 1): void
{
    $insert = new class($userId, $seq) implements Action, Free
    {
        public function __construct(public string $userId, public int $seq) {}

        public function handle(ActionContext $context): array
        {
            DB::table('conversation_reads')->insert([
                'id' => (string) Str::uuid7(), 'company_id' => $context->companyId(), 'user_id' => $this->userId, 'seen_seq' => $this->seq, 'seen_at' => now(),
            ]);

            return [];
        }
    };
    UserContext::run($contextUserId, fn () => app(Actions::class)->run(Actor::system($companyId), $insert));
}

it('firma A s ID firmy B dostane 404 a Minule ve firmě B nevznikne', function () {
    ['token' => $token] = CompanyDetailsApi::owner($this);
    ['company' => $foreign, 'user' => $owner] = CompanyDetailsApi::owner($this);

    $this->withToken($token)->putJson("/api/companies/{$foreign}/conversation/seen", ['seq' => 1], IdempotencyKey::header())->assertNotFound();

    expect(visibleReads($foreign, $owner->id))->toBe(0);
});

it('Minule má každý člen firmy svoje: moje posunutí kolegovi větu nezmění', function () {
    ['token' => $token, 'company' => $company, 'user' => $owner] = CompanyDetailsApi::owner($this);
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($company), $colleague, 'member');
    Conversations::assistantText(Companies::find($company), $owner->id);

    $this->withToken($token)->putJson("/api/companies/{$company}/conversation/seen", ['seq' => 1], IdempotencyKey::header())->assertOk();
    // Kolegův rozhovor je prázdný: seq 1 v něm není, i když v mém je.
    $this->withToken($colleagueToken)->putJson("/api/companies/{$company}/conversation/seen", ['seq' => 1], IdempotencyKey::header())
        ->assertStatus(422)->assertJsonPath('code', 'unknown_seq');

    $this->withToken($colleagueToken)->getJson("/api/companies/{$company}/conversation/day")->assertOk()->assertJsonPath('changes.seen_seq', null);
    $this->withToken($token)->getJson("/api/companies/{$company}/conversation/day")->assertOk()->assertJsonPath('changes.seen_seq', 1);
    expect(visibleReads($company, $colleague->id))->toBe(0)->and(visibleReads($company, $owner->id))->toBe(1);
});

it('Minule posune jen řemeslník sám, ne parťák ani systém', function (string $actor) {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $actors = ['parťák' => Actor::assistantFor($company->id, $me), 'systém' => Actor::system($company->id), 'kolega' => Actor::tradesman($company->id, Proposals::tradesman($company))];

    $result = UserContext::run($me, fn () => app(Actions::class)->run($actors[$actor], new MarkSeen($me, 1)));

    expect($result->data['code'] ?? null)->toBe('not_conversation_owner')->and(visibleReads($company->id, $me))->toBe(0);
})->with(['parťák', 'systém', 'kolega']);

it('Minule bez viděného záznamu nevznikne ani mimo HTTP: seq 0 odmítne akce i databáze', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);

    $result = UserContext::run($me, fn () => app(Actions::class)->run(Actor::tradesman($company->id, $me), new MarkSeen($me, 0)));

    expect($result->data['code'] ?? null)->toBe('unknown_seq')
        ->and(fn () => rawRead($company->id, $me, $me, 0))->toThrow(QueryException::class, 'conversation_reads_seen_seq_check')
        ->and(visibleReads($company->id, $me))->toBe(0);
});

it('databáze sama odmítne Minule cizího uživatele i bez kontroly v kódu', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $colleague = Proposals::tradesman($company);
    $outsider = Proposals::tradesman(Companies::two()[1]);

    expect(fn () => rawRead($company->id, $colleague, $me))->toThrow(QueryException::class, 'row-level security')
        ->and(fn () => rawRead($company->id, $outsider, $outsider))->toThrow(QueryException::class, 'foreign key')
        ->and(fn () => rawRead($company->id, $me, $me))->not->toThrow(QueryException::class)
        ->and(visibleReads($company->id, $me))->toBe(1)
        ->and(visibleReads($company->id, $colleague))->toBe(0);
});
