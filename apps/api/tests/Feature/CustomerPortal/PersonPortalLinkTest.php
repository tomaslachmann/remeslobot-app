<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Calendar\AppointmentState;
use App\Domain\CustomerPortal\PortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Support\Random\RandomToken;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsideAction;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Quotes;

/*
 * Odkaz do portálu na člověka (#1881, díl 4/5 story #1659): odkaz bez zakázky patří přímo příjemci. Kroky vázané na
 * zakázku (termín, nabídka) přes něj nejdou, ani u zakázky téhož zákazníka: stránka odpoví jako u neplatného odkazu.
 * Odkaz tu vzniká přímo zápisem otisku; zprávou s fakturou bez zakázky ho vydává `PortalMessages` (#1907, InvoiceSendTest).
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

beforeEach(function () {
    Outbound::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});
afterEach(fn () => Outbound::resetClock());

/** Odkaz na člověka `$personId` bez zakázky; vrací token do URL. */
function personLinkToken(Appointments $scene, string $personId): string
{
    $token = RandomToken::urlSafe();
    InsideAction::run($scene->company->id, fn () => PortalLink::query()->create(['id' => (string) Str::uuid7(), 'job_id' => null, 'person_id' => $personId, 'token_hash' => hash('sha256', $token)]));

    return $token;
}

/** Odeslaná nabídka u zakázky scény; vrací ID nabídky a její odeslané verze. */
function personLinkQuote(Appointments $scene): array
{
    $quote = CompanyActions::run($scene->company, new CreateQuote($scene->jobId, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($scene->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $revision = CompanyContext::run($scene->company->id, fn () => DB::table('quote_revisions')->where('quote_id', $quote)->whereNotNull('sent_at')->value('id'));

    return [$quote, $revision];
}

it('stránka odkazu na člověka platí bez zakázky: bez řádku zakázky, termínů a nabídek', function () {
    $scene = Appointments::scene();
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    personLinkQuote($scene);
    $token = personLinkToken($scene, $scene->customerId);

    $page = $this->get("/p/{$token}")->assertOk()->assertDontSee('Zakázka:')->assertDontSee('name="step"', false);

    expect($page->content())->not->toContain($scene->jobId);
});

it('termín zakázky téhož zákazníka přes odkaz na člověka nejde: stránka neplatného odkazu a termín beze změny', function (string $step) {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $token = personLinkToken($scene, $scene->customerId);
    $before = $scene->load($id);

    $this->post("/p/{$token}", ['key' => (string) Str::uuid7(), 'step' => $step, 'subject' => $id, 'version' => $before->version])
        ->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect($scene->load($id)->state)->toBe($before->state)->and($scene->load($id)->version)->toBe($before->version);
})->with(['potvrdit' => ['confirm'], 'zrušit' => ['cancel']]);

it('nabídka zakázky téhož zákazníka přes odkaz na člověka nejde: dotaz ani přijetí', function () {
    $scene = Appointments::scene();
    [$quote, $revision] = personLinkQuote($scene);
    $token = personLinkToken($scene, $scene->customerId);

    $this->post("/p/{$token}", ['key' => (string) Str::uuid7(), 'step' => 'ask', 'subject' => $quote, 'text' => 'Šlo by to dřív?'])
        ->assertNotFound()->assertSee('Tento odkaz už neplatí');
    $this->post("/p/{$token}", ['key' => (string) Str::uuid7(), 'step' => 'accept', 'subject' => $revision])
        ->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect(CompanyContext::run($scene->company->id, fn () => DB::table('quotes')->where('id', $quote)->value('state')))->toBe('sent');
});

it('aktér odkazu na člověka nad zakázkou svého zákazníka nic neprovede: strop bez zakázky je fail-closed', function () {
    $scene = Appointments::scene();
    $offered = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $token = personLinkToken($scene, $scene->customerId);
    $link = app(PortalLinks::class)->open($token) ?? throw new LogicException('Odkaz na člověka neplatí.');

    $actor = CompanyContext::run($scene->company->id, fn (): Actor => app(PortalLinks::class)->actor($link));
    $ceiling = $actor->ceiling;

    expect($actor->id)->toBe($scene->customerId)
        ->and([$ceiling?->limit, $ceiling?->personId, $ceiling?->scoped, $ceiling?->grantsArea(), $ceiling?->jobId])->toBe([Verdict::Execute, $scene->customerId, true, false, null])
        ->and($ceiling?->jobRefusal(fn () => $scene->jobId)?->reasonCode)->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and($ceiling?->jobRefusal(fn () => null))->toBeNull()
        ->and($scene->confirm($actor, $offered)->rejectionCode(''))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and($scene->load($offered)->state)->toBe(AppointmentState::AwaitingCustomer);
});

it('odvolaný odkaz na člověka neplatí a událost nese prázdnou zakázku', function () {
    $scene = Appointments::scene();
    $token = personLinkToken($scene, $scene->customerId);
    $link = app(PortalLinks::class)->open($token) ?? throw new LogicException('Odkaz na člověka neplatí.');

    expect(app(PortalLinks::class)->revoke($scene->tradesman(), $link->id)->ok())->toBeTrue();

    $this->get("/p/{$token}")->assertNotFound();
    $payload = CompanyContext::run($scene->company->id, fn () => DB::table('domain_events')->where('type', 'portal_link.revoked')->where('aggregate_id', $link->id)->value('payload'));
    expect(json_decode((string) $payload, true))->toBe(['job_id' => null, 'person_id' => $scene->customerId]);
});
