<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Proposals\Proposals as DomainProposals;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Stopa nahrazené otázky (#693, CONTEXT: Nahrazení otázky) přes API pro mobil: výpis návrhů řekne,
 * kterou otázku nový návrh nahradil, a den rozhovoru drží stopu i bez ťuknutí, po odpovědi na
 * nástupce a po změně dne. Člen ani jiná firma se přes ni nedozví o kartě, kterou nevidí.
 */

const OPEN_PROPOSALS = '/companies/{company}/proposals';

const CONVERSATION_DAY = '/companies/{company}/conversation/day';

beforeEach(function () {
    $this->travelTo('2026-11-09 08:15:00');
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    $this->firm = Companies::find($this->companyId);
    $this->room = Proposals::room($this->firm);
});

/** Bára otázku nahradí novou se stejným subjektem; vrátí ID nástupce. */
function replaceOpenQuestion(Company $company, string $subject, string $question, string $subjectType = 'room'): string
{
    $replacement = Proposals::make('question', ['kind' => 'text', 'text' => 'Odvezeš starý kotel Junkers?'], $subject, subjectType: $subjectType);

    return Proposals::id(app(DomainProposals::class)->supersede(Actor::assistant($company->id), $question, $replacement));
}

/** Otázka v soukromém rozhovoru člena `$owner`. */
function privateQuestion(Company $company, string $owner): string
{
    return Proposals::id(Proposals::raise($company, 'question', ['kind' => 'text', 'text' => 'Napsat Novákové?'], $owner, subjectType: 'conversation'));
}

function dayOf(mixed $test, string $token, string $company, ?string $date = null): TestResponse
{
    return $test->withToken($token)->getJson("/api/companies/{$company}/conversation/day".($date === null ? '' : "?date={$date}"));
}

/** @return list<string> ID nahrazených otázek ve stopě dne */
function tracedIn(TestResponse $day): array
{
    return array_column($day->assertOk()->json('superseded_proposals'), 'proposal_id');
}

/** @return array<string, array<string, mixed>> návrhy z výpisu podle ID */
function listedFor(mixed $test, string $token, string $company): array
{
    return array_column($test->withToken($token)->getJson("/api/companies/{$company}/proposals")->assertOk()->json('proposals'), null, 'id');
}

it('výpis řekne, kterou otázku nový návrh nahradil; ostatní návrhy to pole nemají', function () {
    $plain = Proposals::question($this->firm, $this->room);
    $old = Proposals::question($this->firm, $this->room);
    $new = replaceOpenQuestion($this->firm, $this->room, $old);

    $list = $this->withToken($this->token)->getJson("/api/companies/{$this->companyId}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', OPEN_PROPOSALS);
    $listed = array_column($list->json('proposals'), null, 'id');

    expect(array_keys($listed))->toEqualCanonicalizing([$plain, $new])
        ->and($listed[$new]['supersedes_id'])->toBe($old)
        ->and($listed[$plain])->not->toHaveKey('supersedes_id');
});

it('nahrazená otázka nechá stopu ve dni bez ťuknutí a bez nového záznamu', function () {
    $old = Proposals::question($this->firm, $this->room);
    $this->travelTo('2026-11-09 09:00:00');
    $new = replaceOpenQuestion($this->firm, $this->room, $old);

    $day = dayOf($this, $this->token, $this->companyId)->assertOk();

    ApiContract::matches($day, 'GET', CONVERSATION_DAY);
    expect($day->json('superseded_proposals'))->toBe([['proposal_id' => $old, 'successor_id' => $new, 'superseded_at' => '2026-11-09T09:00:00Z']])
        ->and($day->json('entries'))->toBe([]);
});

it('den bez nahrazení má prázdnou stopu, ani když Bára otázku jen stáhne', function () {
    $withdrawn = Proposals::question($this->firm, $this->room);
    expect(app(DomainProposals::class)->withdraw(Actor::assistant($this->firm->id), $withdrawn, (string) Str::uuid7())->ok())->toBeTrue();

    $day = dayOf($this, $this->token, $this->companyId)->assertOk();

    ApiContract::matches($day, 'GET', CONVERSATION_DAY);
    expect($day->json('superseded_proposals'))->toBe([]);
});

it('stopa zůstane po odpovědi na nástupce, kdy výpis žádnou otázku nenese', function () {
    $old = Proposals::question($this->firm, $this->room);
    $new = replaceOpenQuestion($this->firm, $this->room, $old);

    expect(Proposals::answer($this->firm, $this->userId, $new, ['text' => 'Odvezu.'])->ok())->toBeTrue()
        ->and(listedFor($this, $this->token, $this->companyId))->toBe([])
        ->and(tracedIn(dayOf($this, $this->token, $this->companyId)))->toBe([$old]);
});

it('po změně dne stopa zůstává u svého dne a do nového nepřejde', function () {
    $old = Proposals::question($this->firm, $this->room);
    replaceOpenQuestion($this->firm, $this->room, $old);

    $this->travelTo('2026-11-10 08:00:00');

    expect(tracedIn(dayOf($this, $this->token, $this->companyId)))->toBe([])
        ->and(tracedIn(dayOf($this, $this->token, $this->companyId, '2026-11-09')))->toBe([$old]);
});

it('stopa patří ke dni nahrazení v pásmu firmy, i když otázka vznikla dřív', function () {
    $old = Proposals::question($this->firm, $this->room);
    // 00:30 v Praze 10. 11.; v UTC je ještě 9. 11.
    $this->travelTo('2026-11-09 23:30:00');
    replaceOpenQuestion($this->firm, $this->room, $old);

    expect(tracedIn(dayOf($this, $this->token, $this->companyId, '2026-11-09')))->toBe([])
        ->and(tracedIn(dayOf($this, $this->token, $this->companyId, '2026-11-10')))->toBe([$old]);
});

it('nahrazení přesně o půlnoci firmy patří k novému dni', function () {
    $old = Proposals::question($this->firm, $this->room);
    // 23:00 UTC je 10. 11. 00:00 v Praze: spodní mez dne platí, horní ne.
    $this->travelTo('2026-11-09 23:00:00');
    replaceOpenQuestion($this->firm, $this->room, $old);

    expect(tracedIn(dayOf($this, $this->token, $this->companyId, '2026-11-09')))->toBe([])
        ->and(tracedIn(dayOf($this, $this->token, $this->companyId, '2026-11-10')))->toBe([$old]);
});

it('stopy jsou podle času nahrazení, ne podle pořadí zápisu', function () {
    $later = Proposals::question($this->firm, $this->room);
    $earlier = Proposals::question($this->firm, $this->room);
    $this->travelTo('2026-11-09 10:00:00');
    replaceOpenQuestion($this->firm, $this->room, $later);
    $this->travelTo('2026-11-09 09:00:00');
    replaceOpenQuestion($this->firm, $this->room, $earlier);

    expect(tracedIn(dayOf($this, $this->token, $this->companyId)))->toBe([$earlier, $later]);
});

it('v řetězu nahrazení má stopu každý článek, od nejstaršího', function () {
    $first = Proposals::question($this->firm, $this->room);
    $this->travelTo('2026-11-09 09:00:00');
    $second = replaceOpenQuestion($this->firm, $this->room, $first);
    $this->travelTo('2026-11-09 09:30:00');
    $third = replaceOpenQuestion($this->firm, $this->room, $second);

    expect(array_column(dayOf($this, $this->token, $this->companyId)->json('superseded_proposals'), 'successor_id', 'proposal_id'))
        ->toBe([$first => $second, $second => $third])
        ->and(listedFor($this, $this->token, $this->companyId)[$third]['supersedes_id'])->toBe($second);
});

it('nahrazení otázky ze soukromého rozhovoru kolega nevidí ani ve výpisu, ani ve dni', function () {
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $colleague, 'member');
    $old = privateQuestion($this->firm, $this->userId);
    $new = replaceOpenQuestion($this->firm, $this->userId, $old, 'conversation');

    expect(listedFor($this, $this->token, $this->companyId)[$new]['supersedes_id'])->toBe($old)
        ->and(tracedIn(dayOf($this, $this->token, $this->companyId)))->toBe([$old])
        ->and(listedFor($this, $colleagueToken, $this->companyId))->toBe([])
        ->and(tracedIn(dayOf($this, $colleagueToken, $this->companyId)))->toBe([]);
});

it('stopu otázky místnosti vidí každý člen firmy, jako kartu samu', function () {
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $colleague, 'member');
    $old = Proposals::question($this->firm, $this->room);
    $new = replaceOpenQuestion($this->firm, $this->room, $old);

    expect(listedFor($this, $colleagueToken, $this->companyId)[$new]['supersedes_id'])->toBe($old)
        ->and(tracedIn(dayOf($this, $colleagueToken, $this->companyId)))->toBe([$old]);
});

it('firma B stopu firmy A nevidí: ve svém dni nic, s ID firmy A 404', function () {
    ['token' => $otherToken, 'company' => $otherCompany] = CompanyDetailsApi::owner($this);
    $old = Proposals::question($this->firm, $this->room);
    replaceOpenQuestion($this->firm, $this->room, $old);

    expect(tracedIn(dayOf($this, $otherToken, $otherCompany)))->toBe([])
        ->and(listedFor($this, $otherToken, $otherCompany))->toBe([]);
    dayOf($this, $otherToken, $this->companyId)->assertNotFound();
    $this->withToken($otherToken)->getJson("/api/companies/{$this->companyId}/proposals")->assertNotFound();
});
