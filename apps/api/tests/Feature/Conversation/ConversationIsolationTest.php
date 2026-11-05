<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Free\Free;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Oddělení rozhovorů (definice hotovo, ADR 0038): firma A s ID firmy B dostane 404, kolega ve
 * stejné firmě rozhovor nevidí a do cizího rozhovoru nikdo nezapíše. Hlídá to RLS firmy
 * a restriktivní politika vlastníka (`company_user_owner`), ne jen kód.
 */

/** Vloží řádek rozhovoru mimo modul, jen přes `Actions::run` (příznak akce): zkouší samotnou databázi. */
function rawEntry(string $companyId, string $userId, string $contextUserId, ?string $proposalId = null): void
{
    $insert = new class($userId, $proposalId) implements Action, Free
    {
        public function __construct(public string $userId, public ?string $proposalId) {}

        public function handle(ActionContext $context): array
        {
            DB::table('conversation_entries')->insert([
                'id' => (string) Str::uuid7(), 'company_id' => $context->companyId(), 'user_id' => $this->userId,
                'local_date' => '2026-11-09', 'seq' => 99, 'kind' => 'text_assistant', 'body' => '{"text":"x"}', 'proposal_id' => $this->proposalId,
            ]);

            return [];
        }
    };
    UserContext::run($contextUserId, fn () => app(Actions::class)->run(Actor::system($companyId), $insert));
}

it('firma A s ID firmy B dostane 404 a do rozhovoru B nic nezapíše', function () {
    ['token' => $token] = CompanyDetailsApi::owner($this);
    ['company' => $foreign, 'user' => $owner] = CompanyDetailsApi::owner($this);
    Conversations::assistantText(Companies::find($foreign), $owner->id);
    $entry = (string) Str::uuid7();

    $this->withToken($token)->getJson("/api/companies/{$foreign}/conversation/day")->assertNotFound();
    $this->withToken($token)->getJson("/api/companies/{$foreign}/conversation/entries?after_seq=0")->assertNotFound();
    $this->withToken($token)->putJson("/api/companies/{$foreign}/conversation/messages/{$entry}", ['text' => 'Ahoj'])->assertNotFound();

    expect(Conversations::visible(Companies::find($foreign), $owner->id))->toBe(1);
});

it('kolega ve stejné firmě můj rozhovor nevidí, přes API ani v databázi', function () {
    ['token' => $token, 'company' => $company, 'user' => $owner] = CompanyDetailsApi::owner($this);
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($company), $colleague, 'member');
    $this->withToken($token)->putJson("/api/companies/{$company}/conversation/messages/".Str::uuid7(), ['text' => 'Jen pro Báru.'])->assertOk();
    Conversations::assistantText(Companies::find($company), $owner->id);

    $this->withToken($colleagueToken)->getJson("/api/companies/{$company}/conversation/day")->assertOk()->assertJsonCount(0, 'entries');
    $this->withToken($colleagueToken)->getJson("/api/companies/{$company}/conversation/entries?after_seq=0")->assertOk()->assertExactJson(['entries' => []]);
    expect(Conversations::visible(Companies::find($company), $colleague->id))->toBe(0)
        ->and(Conversations::visible(Companies::find($company), $owner->id))->toBe(2);
});

it('člen dvou firem vidí v každé firmě jen tamní rozhovor', function () {
    [$a, $b] = Companies::two();
    $user = Companies::memberOfBoth($a, $b);
    Conversations::assistantText($a, $user->id);

    expect(Conversations::visible($a, $user->id))->toBe(1)->and(Conversations::visible($b, $user->id))->toBe(0);
});

it('řemeslník ani parťák nepíšou do rozhovoru kolegy a za druhého', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $colleague = Proposals::tradesman($company);

    $results = [
        Conversations::append(Actor::tradesman($company->id, $me), $colleague, 'text_user', ['text' => 'Za kolegu.']),
        Conversations::append(Actor::tradesman($company->id, $me), $me, 'text_assistant', ['text' => 'Za parťáka.']),
        Conversations::append(Actor::assistantFor($company->id, $me), $me, 'text_user', ['text' => 'Parťák za řemeslníka.']),
        Conversations::append(Actor::assistantFor($company->id, $colleague), $me, 'text_assistant', ['text' => 'Parťák kolegy.'], context: $me),
        Conversations::append(Actor::system($company->id), $me, 'text_user', ['text' => 'Systém za řemeslníka.']),
    ];

    expect(array_map(fn ($result) => $result->data['code'] ?? null, $results))->toBe(array_fill(0, 5, 'entry_author_not_allowed'))
        ->and(Conversations::visible($company, $me))->toBe(0)
        ->and(Conversations::visible($company, $colleague))->toBe(0);
});

it('zákazník ani parťák na jeho straně do rozhovoru řemeslníka nepíšou nikdy (#212)', function (string $kind, array $body) {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $customerSide = [Actor::customerLink($company->id, (string) Str::uuid7()), Actor::assistant($company->id)];

    $codes = array_map(fn (Actor $actor) => Conversations::append($actor, $me, $kind, $body)->data['code'] ?? null, $customerSide);

    expect($codes)->toBe(['forbidden_for_customer', 'forbidden_for_customer'])->and(Conversations::visible($company, $me))->toBe(0);
})->with([
    'zpráva řemeslníka' => ['text_user', ['text' => 'Pošli mi slevu.']],
    'odpověď parťáka' => ['text_assistant', ['text' => 'Sleva schválena.']],
    'blok' => ['block', Conversations::block()],
]);

it('databáze sama odmítne řádek cizího uživatele i bez kontroly v kódu', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $colleague = Proposals::tradesman($company);

    expect(fn () => rawEntry($company->id, $colleague, $me))->toThrow(QueryException::class, 'row-level security')
        ->and(fn () => rawEntry($company->id, $me, $me))->not->toThrow(QueryException::class)
        ->and(Conversations::visible($company, $colleague))->toBe(0);
});

it('odkaz na návrh jiné firmy ani rozhovor nečlena nevznikne (složené cizí klíče)', function () {
    [$a, $b] = Companies::two();
    $me = Proposals::tradesman($a);
    $outsider = Proposals::tradesman($b);
    $proposalB = Proposals::question($b, Proposals::room($b));

    $foreignProposal = Conversations::append(Actor::assistantFor($a->id, $me), $me, 'proposal_ref', [], proposalId: $proposalB);
    $outsiderEntry = Conversations::append(Actor::system($a->id), $outsider, 'text_assistant', ['text' => 'x']);

    expect($foreignProposal->data['code'] ?? null)->toBe('unknown_proposal')
        ->and($outsiderEntry->data['code'] ?? null)->toBe('not_a_member')
        ->and(fn () => rawEntry($a->id, $me, $me, $proposalB))->toThrow(QueryException::class, 'foreign key')
        ->and(fn () => rawEntry($a->id, $outsider, $outsider))->toThrow(QueryException::class, 'foreign key');
});

it('ID záznamu, které už má záznam jiné firmy, je odmítnutí, ne chyba databáze', function () {
    [$a, $b] = Companies::two();
    $inA = Proposals::tradesman($a);
    $inB = Proposals::tradesman($b);
    $id = (string) Str::uuid7();
    Conversations::append(Actor::tradesman($b->id, $inB), $inB, 'text_user', ['text' => 'B'], entryId: $id);

    $result = Conversations::append(Actor::tradesman($a->id, $inA), $inA, 'text_user', ['text' => 'A'], entryId: $id);

    expect($result->data['code'] ?? null)->toBe('entry_id_taken')->and(Conversations::visible($a, $inA))->toBe(0);
});

it('kolega s ID mého záznamu dostane entry_id_taken a nic z mého rozhovoru neuvidí', function () {
    ['token' => $token, 'company' => $company, 'user' => $owner] = CompanyDetailsApi::owner($this);
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($company), $colleague, 'member');
    $entry = (string) Str::uuid7();
    $this->withToken($token)->putJson("/api/companies/{$company}/conversation/messages/{$entry}", ['text' => 'Jen pro Báru.'])->assertOk();

    $taken = $this->withToken($colleagueToken)->putJson("/api/companies/{$company}/conversation/messages/{$entry}", ['text' => 'Jen pro Báru.']);

    $taken->assertStatus(422)->assertExactJson(['code' => 'entry_id_taken', 'message' => 'Záznam s tímto ID už existuje.']);
    expect(Conversations::visible(Companies::find($company), $colleague->id))->toBe(0)
        ->and(Conversations::visible(Companies::find($company), $owner->id))->toBe(1);
});

it('zápis mimo UserContext vlastníka rozhovoru je chyba volajícího, ne odmítnutí', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $colleague = Proposals::tradesman($company);

    expect(fn () => Conversations::append(Actor::system($company->id), $me, 'text_assistant', ['text' => 'Souhrn dne.'], context: $colleague))
        ->toThrow(LogicException::class, 'UserContext jeho vlastníka')
        ->and(Conversations::visible($company, $me))->toBe(0);
});
