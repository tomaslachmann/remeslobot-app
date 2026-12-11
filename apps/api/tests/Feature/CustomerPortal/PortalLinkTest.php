<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Actions\RevokePortalLink;
use App\Domain\CustomerPortal\Internal\Actions\IssuePortalLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RemoveJobContact;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\PriceList\Actions\AddPriceListItem;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Rules\Actions\AgreeRule;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Odkaz do portálu (#34, ADR 0047), šev 1: vydání a odvolání jdou přes `Actions::run`, server drží
 * jen otisk tokenu a aktér „zákazník přes odkaz“ jedná jen v rozsahu zákazníka své zakázky.
 */

/** @return array{0: Company, 1: string, 2: string} firma, zákazník a jeho zakázka */
function portalScene(): array
{
    $company = Companies::create('Hájek podlahy');
    $customer = People::create($company, 'Jana Horáková', '+420777000111');

    return [$company, $customer, Jobs::create($company, $customer, 'Koupelna Horáková')];
}

function portalLinks(): PortalLinks
{
    return app(PortalLinks::class);
}

/** Vydá odkaz za řemeslníka a vrátí token. */
function portalToken(Company $company, string $job, string $person): string
{
    return portalLinks()->issue(Rules::tradesman($company), $job, $person);
}

/** Kód odmítnutí vydání, nebo `null`, když odkaz vznikl. */
function portalIssueRefusal(Actor $actor, string $job, string $person): ?string
{
    try {
        portalLinks()->issue($actor, $job, $person);
    } catch (Rejection $rejection) {
        return $rejection->reasonCode;
    }

    return null;
}

it('vydaný token otevře odkaz zakázky a příjemce; server drží jen jeho otisk', function () {
    [$company, $customer, $job] = portalScene();

    $token = portalToken($company, $job, $customer);
    $link = portalLinks()->open($token);
    $stored = CompanyContext::run($company->id, fn () => json_encode([
        DB::table('portal_links')->get()->all(),
        DB::table('action_invocations')->get()->all(),
        DB::table('domain_events')->get()->all(),
    ]));

    expect(strlen($token))->toBe(43)
        ->and($link?->only(['company_id', 'job_id', 'person_id']))->toBe(['company_id' => $company->id, 'job_id' => $job, 'person_id' => $customer])
        ->and($link?->toArray())->not->toHaveKey('token_hash')
        ->and($stored)->toContain(hash('sha256', $token))->not->toContain($token)
        ->and(Jobs::events($company, 'portal_link.'))->toBe([
            ['type' => 'portal_link.issued', 'aggregate_id' => $link?->id, 'payload' => ['job_id' => $job, 'person_id' => $customer]],
        ]);
});

it('každé vydání je nový odkaz s jiným tokenem a starší platí dál', function () {
    [$company, $customer, $job] = portalScene();

    $first = portalToken($company, $job, $customer);
    $second = portalToken($company, $job, $customer);

    expect($first)->not->toBe($second)
        ->and(portalLinks()->open($first)?->id)->not->toBe(portalLinks()->open($second)?->id)
        ->and(Jobs::count($company, 'portal_links'))->toBe(2);
});

it('neznámý, prázdný ani příliš dlouhý token nic neotevře', function (Closure $token) {
    [$company, $customer, $job] = portalScene();
    $issued = portalToken($company, $job, $customer);

    expect(portalLinks()->open($token($issued)))->toBeNull();
})->with([
    'neznámý' => [fn () => rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')],
    'prázdný' => [fn () => ''],
    'delší než token' => [fn (string $issued) => $issued.str_repeat('A', 30)],
    'otisk místo tokenu' => [fn (string $issued) => hash('sha256', $issued)],
    'jiná velikost písmen' => [fn (string $issued) => strtolower($issued) === $issued ? strtoupper($issued) : strtolower($issued)],
]);

it('odvolaný odkaz už nic neotevře, druhé odvolání nic nemění a ostatní odkazy platí dál', function () {
    [$company, $customer, $job] = portalScene();
    $revoked = portalToken($company, $job, $customer);
    $kept = portalToken($company, $job, $customer);
    $linkId = (string) portalLinks()->open($revoked)?->id;

    $first = portalLinks()->revoke(Rules::tradesman($company), $linkId);
    $second = portalLinks()->revoke(Rules::tradesman($company), $linkId);

    expect($first->ok())->toBeTrue()->and($second->ok())->toBeTrue()
        ->and(portalLinks()->open($revoked))->toBeNull()
        ->and(portalLinks()->open($kept))->not->toBeNull()
        ->and(array_column(Jobs::events($company, 'portal_link.revoked'), 'aggregate_id'))->toBe([$linkId]);
});

it('odkaz platí 90 dní po konci zakázky, pak už ne', function () {
    [$company, $customer, $job] = portalScene();
    $token = portalToken($company, $job, $customer);
    $this->travel(200)->days();
    expect(portalLinks()->open($token))->not->toBeNull('rozdělaná zakázka lhůtu nemá');

    Jobs::run($company, new OverrideJobStatus($job, JobStatus::Completed, 1), actor: Rules::tradesman($company));
    // Lhůta je 90 dní (ADR 0047), číslem, ne konstantou: jiná lhůta v kódu test shodí.
    $this->travel(89)->days();
    expect(portalLinks()->open($token))->not->toBeNull();

    $this->travel(2)->days();
    expect(portalLinks()->open($token))->toBeNull();
});

it('odkaz dostane jen zákazník zakázky nebo její kontaktní osoba', function () {
    [$company, $customer, $job] = portalScene();
    $contact = People::create($company, 'Petr Výbor', '+420777000222');
    $stranger = People::create($company, 'Karel Cizí', '+420777000333');
    Jobs::run($company, new AddJobContact($job, $contact));

    expect(portalIssueRefusal(Rules::tradesman($company), $job, $stranger))->toBe(IssuePortalLink::NOT_RECIPIENT)
        ->and(portalLinks()->open(portalToken($company, $job, $contact))?->person_id)->toBe($contact)
        ->and(Jobs::count($company, 'portal_links'))->toBe(1);
});

it('odkaz kontaktní osobě patří zákazníkovi zakázky: strop jeho rozsahu vydání pustí, strop kontaktní osoby ne', function () {
    [$company, $customer, $job] = portalScene();
    $contact = People::create($company, 'Petr Výbor', '+420777000222');
    Jobs::run($company, new AddJobContact($job, $contact));
    $under = fn (string $scope): Actor => Rules::tradesman($company)->under(VerdictCeiling::gate(Verdict::Execute, $scope, true));

    expect(portalIssueRefusal($under($customer), $job, $contact))->toBeNull()
        ->and(portalIssueRefusal($under($contact), $job, $contact))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and(Jobs::count($company, 'portal_links'))->toBe(1);
});

it('kontaktní osobě odebrané ze zakázky odkaz přestane platit', function () {
    [$company, , $job] = portalScene();
    $contact = People::create($company, 'Petr Výbor', '+420777000222');
    Jobs::run($company, new AddJobContact($job, $contact));
    $token = portalToken($company, $job, $contact);

    Jobs::run($company, new RemoveJobContact($job, $contact));

    expect(portalLinks()->open($token))->toBeNull();
});

it('odkaz nevydá ani neodvolá zákazník přes odkaz ani parťák v rozhovoru se zákazníkem', function (Closure $actor) {
    [$company, $customer, $job] = portalScene();
    $linkId = (string) portalLinks()->open($token = portalToken($company, $job, $customer))?->id;

    expect(portalIssueRefusal($actor($company, $customer), $job, $customer))->toBe('forbidden_for_customer')
        ->and(portalLinks()->revoke($actor($company, $customer), $linkId)->rejectionCode(''))->toBe('forbidden_for_customer')
        ->and(portalLinks()->open($token))->not->toBeNull()
        ->and(Jobs::count($company, 'portal_links'))->toBe(1);
})->with([
    'zákazník přes odkaz' => [fn (Company $company, string $customer) => Actor::customerLink($company->id, $customer)],
    'parťák v rozhovoru se zákazníkem' => [fn (Company $company) => Actor::assistant($company->id)],
]);

it('sloučenému člověku se odkaz nevydá a jeho dřívější odkaz přejde na výsledného', function () {
    [$company, $customer, $job] = portalScene();
    $duplicate = People::create($company, 'Jana H.', '+420777000444');
    Jobs::run($company, new AddJobContact($job, $duplicate));
    $token = portalToken($company, $job, $duplicate);

    People::merge($company, $duplicate, $customer);

    expect(portalLinks()->open($token)?->person_id)->toBe($customer)
        ->and(portalIssueRefusal(Rules::tradesman($company), $job, $duplicate))->toBe(UnmergedPerson::MERGED);
});

it('aktér z odkazu jedná jen v rozsahu zákazníka zakázky: cizího zákazníka, ceník ani dohody nezmění', function (bool $viaContact) {
    [$company, $customer, $job] = portalScene();
    $contact = People::create($company, 'Petr Výbor', '+420777000222');
    Jobs::run($company, new AddJobContact($job, $contact));
    $otherJob = Jobs::create($company, People::create($company, 'Karel Malý', '+420777000333'), 'Kuchyň Malý');
    $recipient = $viaContact ? $contact : $customer;
    $link = portalLinks()->open(portalToken($company, $job, $recipient));
    $actor = CompanyContext::run($company->id, fn () => portalLinks()->actor($link ?? throw new LogicException('Odkaz se neotevřel.')));
    $helper = People::create($company, 'Ivan Pomocník', '+420777000555');

    expect([$actor->kind->value, $actor->companyId, $actor->id, $actor->ceiling?->personId, $actor->ceiling?->scoped])
        ->toBe(['customer_link', $company->id, $recipient, $customer, true])
        ->and(CompanyActions::run($company, new AddJobContact($otherJob, $helper), actor: $actor)->rejectionCode(''))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and(CompanyActions::run($company, new AddPriceListItem('Pokládka vinylu', 'm2', 45000, null, PriceListItemOrigin::Manual), actor: $actor)->rejectionCode(''))->toBe('forbidden_for_customer')
        ->and(CompanyActions::run($company, new AgreeRule('free_text', 'company', null, 'Sleva deset procent.', 'sentence'), actor: $actor)->rejectionCode(''))->toBe('forbidden_for_customer')
        ->and(CompanyActions::run($company, new RevokePortalLink((string) $link?->id), actor: $actor)->rejectionCode(''))->toBe('forbidden_for_customer')
        ->and(Jobs::load($company, $otherJob)->contacts)->toHaveCount(0)
        ->and(Jobs::count($company, 'price_list_items'))->toBe(0)
        ->and(Jobs::count($company, 'rules'))->toBe(0);
})->with(['zákazník' => [false], 'kontaktní osoba' => [true]]);

it('databáze odmítne otisk, který není SHA-256', function () {
    [$company, $customer, $job] = portalScene();

    expect(fn () => CompanyActions::run($company, new IssuePortalLink((string) Str::uuid7(), $job, $customer, 'kratky-otisk')))
        ->toThrow(QueryException::class, 'portal_links_token_hash_check');
});
