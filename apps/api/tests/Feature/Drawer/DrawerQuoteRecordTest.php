<?php

use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Quotes;
use Tests\Support\Users\SignIns;

/*
 * Detail nabídky pro aplikaci (#1535): `GET /drawer/records/quotes/{id}` čte stejný druh záznamu jako Bára, jen s částkami
 * v haléřích. Nabídka je odeslaná 9. 11. 2026 a platí do 5. 12. 2026.
 */

beforeEach(function () {
    $this->travelTo('2026-11-09 09:00:00');
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->quote = Quotes::create($this->firm);
    expect(Quotes::run($this->firm, SendQuote::direct($this->quote, 1))->ok())->toBeTrue();
    $this->show = fn (string $id, ?string $token = null, ?string $company = null) => $this->withToken($token ?? $this->token)
        ->getJson('/api/companies/'.($company ?? $this->company).'/drawer/records/quotes/'.$id);
});

it('detail nese hlavičku, verze s částkou v haléřích a příběh', function () {
    $read = ($this->show)($this->quote)->assertOk();

    expect($read->json())->toMatchArray([
        'address' => "quotes/{$this->quote}",
        'state' => 'sent',
        'lapsed' => false,
        'job_title' => 'Koupelna Nováková',
        'customer_name' => 'Jan Novák',
        'revision_no' => 1,
        'valid_until' => '2026-12-05',
        'revisions' => [['revision_no' => 1, 'sent_at' => '2026-11-09T10:00:00+01:00', 'accepted' => false, 'payable_hellers' => 700000, 'currency' => 'CZK', 'pdf_revision_id' => null]],
    ]);
    expect(array_column($read->json('story'), 'kind'))->toBe(['created', 'sent']);
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/quotes/{quote}');
});

it('neexistující nabídka a nabídka z firmy B jsou 404', function () {
    ['token' => $foreignToken, 'company' => $foreign] = CompanyDetailsApi::owner($this);
    $theirs = Quotes::create(Companies::find($foreign));

    ($this->show)((string) Str::uuid7())->assertNotFound();
    ($this->show)($theirs)->assertNotFound();
    ($this->show)($theirs, company: $foreign)->assertNotFound();
    ($this->show)($theirs, $foreignToken, $foreign)->assertOk();
});

it('nabídky vidí jen vlastník: člen dostane odmítnutí records_owner_only, ne 500', function () {
    $memberToken = SignIns::newUser($this);
    Companies::addMember($this->firm, (new User)->forceFill(['id' => (string) app(AccessTokens::class)->userId($memberToken)]), 'member');

    expect(($this->show)($this->quote, $memberToken)->assertUnprocessable()->json('code'))->toBe('records_owner_only');
});
