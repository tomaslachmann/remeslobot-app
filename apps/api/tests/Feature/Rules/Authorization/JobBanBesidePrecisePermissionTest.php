<?php

use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Reason;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * ADR 0051, invariant 2: zpráva, u které se neví, které zakázky se týká, se může týkat kterékoli otevřené zakázky
 * zákazníka. Zákaz na jedné z nich se proto musí rozhodování účastnit vždy, i když o zprávě mluví obecnější zákaz
 * a konkrétnější povolení u zákazníka.
 */
it('zákaz na otevřené zakázce drží zprávu bez určené zakázky, i když má zákazník konkrétnější povolení než zákaz firmy', function () {
    $company = Companies::create('Hájek podlahy');
    $novak = People::create($company, 'Jan Novák', '+420601000001');
    $bathroom = Jobs::create($company, $novak, 'Koupelna');
    Jobs::create($company, $novak, 'Kuchyň');
    Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($company, 'autonomy', 'person', $novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    Rules::agree($company, 'never_initiate', 'job', $bathroom, Rules::COMPOSED, ['forbids' => true]);

    $decision = CompanyContext::run($company->id, fn (): Decision => app(Authorization::class)->decide(
        Act::initiatedMessage('messages', null, false, $novak),
    ));

    expect(array_find($decision->reasons, fn (Reason $reason): bool => $reason->rule->scopeType === 'job')?->says)->toBe(Execution::Deny)
        ->and($decision->execution)->toBe(Execution::Deny);
});
