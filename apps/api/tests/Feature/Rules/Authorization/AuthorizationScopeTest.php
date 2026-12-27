<?php

use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Reason;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Rozsah zakázky, nejistý rozsah, všichni lidé úkonu a důvody v `Authorization::decide` (ADR 0051, #2537; scénáře 12,
 * 14, 15, 23 a 24 přílohy). Kontrakt nad dohodami v databázi; tazatele drží jejich testy a charakterizace z #2536.
 *
 * | Úkon | Dohody | Provedení | Důvody |
 * |---|---|---|---|
 * | zpráva o nabídce zakázky J (12) | zprávy „jednej sama“, peníze „zeptej se“ (firma), Novák nabídky „jednej sama“, na J nepiš | zákaz | všechny čtyři; firemní peníze jako přebitá |
 * | zpráva bez zakázky, rozsah nejistý (14) | na otevřené zakázce J nepiš | zákaz, ptá se na rozsah | zákaz J s nejistým rozsahem |
 * | totéž, rozsah jistý / zakázka J uzavřená / jiná zakázka (23) | | povoleno | |
 * | totéž, zákaz má i člověk | | zákaz, na rozsah se neptá | zákaz člověka |
 * | zpráva bez zakázky, rozsah nejistý (15) | firma zprávy „jednej sama“, na J „zeptej se“ | zeptá se | „zeptej se“ zakázky s nejistým rozsahem, firemní povolení |
 * | zpráva o J / o jiné zakázce / o J cizího zákazníka | | zeptá se / povoleno / povoleno | |
 * | úkon s podpisem, rozsah nejistý (15) | firma podepsané povolení, na J nepodepsané „zeptej se“ | zeptá se | „zeptej se“ zakázky, firemní povolení |
 * | zpráva bez zakázky, rozsah nejistý | na J „jednej sama“, jinde nic | zeptá se: povolení na zakázce se nepoužije | žádné |
 * | zpráva kontaktní osobě za zákazníka | povolení jen u zákazníka | zeptá se: povolení nepokrývá všechny | dohoda bez hlasu o provedení |
 * | zpráva, kterou řemeslník pustil (24) | Novák: nepiš | povoleno | žádné |
 */

function scopeDecide(Company $company, Act $act): Decision
{
    return CompanyContext::run($company->id, fn (): Decision => app(Authorization::class)->decide($act));
}

/** @return list<array{?string, string, bool, bool}> co dohoda říká, rozsah, přebitá, nejistý rozsah */
function scopeReasons(Decision $decision): array
{
    return array_map(fn (Reason $reason): array => [$reason->says?->name, (string) $reason->rule->scopeType, $reason->overruled, $reason->scopeUncertain], $decision->reasons);
}

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->novak = People::create($this->company, 'Jan Novák', '+420601000001');
    $this->job = Jobs::create($this->company, $this->novak);
});

it('scénář 12: čtyři dohody naráz, zákaz zakázky rozhodne a důvody jmenují všechny čtyři', function () {
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money']);
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']);
    Rules::agree($this->company, 'never_initiate', 'job', $this->job, Rules::COMPOSED, ['forbids' => true]);

    $decision = scopeDecide($this->company, Act::initiatedMessage('messages', 'quote_follow_ups', false, $this->novak, jobId: $this->job));
    $reasons = scopeReasons($decision);
    sort($reasons);

    expect($decision->execution)->toBe(Execution::Deny)
        ->and($decision->denial()?->rule->scopeType)->toBe('job')
        ->and($decision->asksScope())->toBeFalse()
        ->and($reasons)->toBe([
            ['Allow', 'company', false, false],
            ['Allow', 'person', false, false],
            ['Deny', 'job', false, false],
            ['RequireApproval', 'company', true, false],
        ])
        // Přebitá dohoda rozhodnutí neurčuje: „zeptej se“ mezi rozhodujícími není.
        ->and($decision->reason(Execution::RequireApproval))->toBeNull();
});

it('scénář 14: zprávu s nejistým rozsahem zakáže zákaz na otevřené zakázce zákazníka a rozhodnutí se ptá na rozsah', function () {
    Rules::agree($this->company, 'never_initiate', 'job', $this->job, Rules::COMPOSED, ['forbids' => true]);
    $act = Act::initiatedMessage('messages', null, false, $this->novak);
    $other = Jobs::create($this->company, $this->novak, 'Kuchyň');

    $uncertain = scopeDecide($this->company, $act->withUncertainScope());

    expect($uncertain->execution)->toBe(Execution::Deny)
        ->and($uncertain->asksScope())->toBeTrue()
        ->and(scopeReasons($uncertain))->toBe([['Deny', 'job', false, true]])
        ->and($uncertain->denial()?->personId)->toBe($this->novak)
        // Jistý rozsah bez zakázky a jiná zakázka (scénář 23): zákaz zakázky je nedrží.
        ->and(scopeDecide($this->company, $act)->denial())->toBeNull()
        ->and(scopeDecide($this->company, Act::initiatedMessage('messages', null, false, $this->novak, jobId: $other)->withUncertainScope())->denial())->toBeNull()
        // Zpráva jinému zákazníkovi se zakázky netýká.
        ->and(scopeDecide($this->company, Act::initiatedMessage('messages', null, false, People::create($this->company, 'Petr Dvořák', '+420601000002'))->withUncertainScope())->denial())->toBeNull();
});

it('scénář 14: uzavřená zakázka možná není a zákaz člověka rozhodne bez otázky na rozsah', function () {
    Rules::agree($this->company, 'never_initiate', 'job', $this->job, Rules::COMPOSED, ['forbids' => true]);
    $act = Act::initiatedMessage('messages', null, false, $this->novak)->withUncertainScope();
    $open = scopeDecide($this->company, $act);
    CompanyActions::run($this->company, new OverrideJobStatus($this->job, JobStatus::Lost, 1, CloseReason::CustomerRejected));

    $closed = scopeDecide($this->company, $act);

    $kitchen = Jobs::create($this->company, $this->novak, 'Kuchyň');
    Rules::agree($this->company, 'never_initiate', 'job', $kitchen, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($this->company, 'never_initiate', 'person', $this->novak, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);
    $both = scopeDecide($this->company, $act);

    expect($open->asksScope())->toBeTrue()
        ->and($closed->denial())->toBeNull()
        ->and($both->execution)->toBe(Execution::Deny)
        ->and($both->asksScope())->toBeFalse()
        ->and(scopeReasons($both))->toBe([['Deny', 'person', false, false]]);
});

it('scénář 15: „zeptej se“ na zakázce podrží zprávu o ní i zprávu s nejistým rozsahem; o jiné zakázce platí povolení firmy', function () {
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    Rules::agree($this->company, 'autonomy', 'job', $this->job, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']);
    $other = Jobs::create($this->company, $this->novak, 'Kuchyň');
    $stranger = People::create($this->company, 'Petr Dvořák', '+420601000002');
    $act = fn (?string $job, string $person): Act => Act::initiatedMessage('messages', null, false, $person, jobId: $job);

    $uncertain = scopeDecide($this->company, $act(null, $this->novak)->withUncertainScope());
    $about = scopeDecide($this->company, $act($this->job, $this->novak));

    expect($uncertain->execution)->toBe(Execution::RequireApproval)
        ->and(scopeReasons($uncertain))->toBe([['RequireApproval', 'job', false, true], ['Allow', 'company', false, false]])
        ->and($uncertain->asksScope())->toBeFalse()
        ->and($about->execution)->toBe(Execution::RequireApproval)
        ->and(scopeReasons($about))->toBe([['RequireApproval', 'job', false, false], ['Allow', 'company', true, false]])
        ->and(scopeDecide($this->company, $act($other, $this->novak))->allowed())->toBeTrue()
        ->and(scopeDecide($this->company, $act(null, $this->novak))->allowed())->toBeTrue()
        // Úkon z brány zakázku nenese: rozsah je nejistý.
        ->and(scopeDecide($this->company, Act::ofArea('messages', $this->novak))->execution)->toBe(Execution::RequireApproval)
        // Zakázka cizího zákazníka o zprávě nerozhoduje.
        ->and(scopeDecide($this->company, $act($this->job, $stranger))->allowed())->toBeTrue()
        ->and(scopeDecide($this->company, $act(null, $stranger)->withUncertainScope())->allowed())->toBeTrue();
});

it('scénář 15 u úkonu s podpisem: „zeptej se“ zakázky podpis nemá a úkon podrží i proti podepsanému povolení firmy', function () {
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'money']);
    $signedAct = fn (?string $job): Act => Act::initiatedMessage('money', null, false, $this->novak, jobId: $job, needsSignedAgreement: true);
    $allowed = scopeDecide($this->company, $signedAct(null)->withUncertainScope());
    Rules::agree($this->company, 'autonomy', 'job', $this->job, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money']);

    $uncertain = scopeDecide($this->company, $signedAct(null)->withUncertainScope());

    expect($allowed->allowed())->toBeTrue()
        ->and($uncertain->execution)->toBe(Execution::RequireApproval)
        ->and(scopeReasons($uncertain))->toBe([['RequireApproval', 'job', false, true], ['Allow', 'company', false, false]])
        ->and([$uncertain->reasons[0]->rule->signed, $uncertain->reasons[1]->rule->signed])->toBe([false, true])
        ->and(scopeDecide($this->company, $signedAct($this->job))->execution)->toBe(Execution::RequireApproval)
        ->and(scopeDecide($this->company, Act::ofArea('money', $this->novak, needsSignedAgreement: true))->execution)->toBe(Execution::RequireApproval);
});

it('povolení na zakázce platí jen pro úkon o ní: u nejistého rozsahu se nepoužije', function () {
    Rules::agree($this->company, 'autonomy', 'job', $this->job, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);

    $uncertain = scopeDecide($this->company, Act::initiatedMessage('messages', null, false, $this->novak)->withUncertainScope());

    expect(scopeDecide($this->company, Act::initiatedMessage('messages', null, false, $this->novak, jobId: $this->job))->allowed())->toBeTrue()
        ->and([$uncertain->execution, $uncertain->reasons])->toBe([Execution::RequireApproval, []]);

    // Povolení na zakázce nic nepodrží: s povolením firmy smí zpráva s nejistým rozsahem odejít.
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    $allowed = scopeDecide($this->company, Act::initiatedMessage('messages', null, false, $this->novak)->withUncertainScope());
    expect($allowed->allowed())->toBeTrue()
        ->and(scopeReasons($allowed))->toBe([['Allow', 'company', false, false]]);
});

it('povolení, které nepokrývá všechny lidi úkonu, o provedení nerozhodne: Bára se zeptá', function () {
    $contact = People::create($this->company, 'Eva Nováková', '+420601000003');
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);

    $both = scopeDecide($this->company, Act::initiatedMessage('messages', null, false, $this->novak, [$contact]));

    Rules::agree($this->company, 'autonomy', 'person', $contact, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']);
    $asked = scopeDecide($this->company, Act::initiatedMessage('messages', null, false, $this->novak, [$contact]));

    expect($both->execution)->toBe(Execution::RequireApproval)
        ->and(scopeReasons($both))->toBe([[null, 'person', false, false]])
        ->and(scopeDecide($this->company, Act::initiatedMessage('messages', null, false, $this->novak))->allowed())->toBeTrue()
        // „Zeptej se“ u příjemce je přísnější než povolení u zákazníka a je první důvod.
        ->and($asked->execution)->toBe(Execution::RequireApproval)
        ->and($asked->reason(Execution::RequireApproval)?->personId)->toBe($contact)
        ->and(array_column(scopeReasons($asked), 0))->toBe(['RequireApproval', 'Allow']);
});

it('scénář 24: zprávu, kterou řemeslník svým „ano“ pustil, jeho zákaz nedrží; bez puštění ano', function () {
    Rules::agree($this->company, 'never_initiate', 'person', $this->novak, Rules::COMPOSED, ['forbids' => true]);
    $act = Act::initiatedMessage(null, null, false, $this->novak);

    expect(scopeDecide($this->company, $act)->execution)->toBe(Execution::Deny)
        ->and(scopeDecide($this->company, $act->withMemberRelease())->execution)->toBe(Execution::Allow)
        ->and(scopeDecide($this->company, $act->withMemberRelease())->reasons)->toBe([]);
});
