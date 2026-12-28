<?php

use App\Domain\Actions\Targets\Certainty;
use App\Domain\Rules\Authorization\Execution;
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
    $kitchen = Jobs::create($company, $novak, 'Kuchyň');
    Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($company, 'autonomy', 'person', $novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    Rules::agree($company, 'never_initiate', 'job', $bathroom, Rules::COMPOSED, ['forbids' => true]);

    $unknownJob = Rules::decide($company, Rules::initiatedMessage('messages', null, false, $novak, certainty: Certainty::Within));
    $kitchenOnly = Rules::decide($company, Rules::initiatedMessage('messages', null, false, $novak, jobId: $kitchen));

    expect($unknownJob->execution)->toBe(Execution::Deny)
        ->and([$unknownJob->denial()?->rule->scopeType, $unknownJob->denial()?->target->possible])->toBe(['job', true])
        // Zákaz firmy přebilo přesnější povolení u Nováka: zprávu o kuchyni, na které zákaz není, Bára poslat smí.
        ->and($kitchenOnly->execution)->toBe(Execution::Allow);
});
