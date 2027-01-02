<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Context\CustomerAgreements\CustomerAgreements;
use App\Domain\Assistant\Context\Dossier\DossierAgreements;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Rules\Kinds\Free\FreeKind;
use App\Domain\Rules\Kinds\Tone\ToneKind;
use App\Domain\Rules\RuleSource;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Volné dohody řemeslníka v tahu zákazníka (#1220, návrh fáze v #1207 „U7“, TODO(#261) z `RoomTurnSubject`
 * a `CompanyScript`): dohody pro všechny zákazníky jsou ve vrstvě 4 před scénářem, dohody jen pro tohoto zákazníka
 * (on, jeho role, jeho otevřená zakázka) ve vrstvě 5 před popisem místnosti. Každá je citovaná se zdrojem a s ID,
 * o které se odpověď opře tvrzením `agreement`. Dohoda jiného zákazníka, jeho zakázky ani jiné firmy tu není.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
});

/**
 * Prompt prvního volání modelu v tahu zákazníka nad novou SMS z čísla `$phone`, ID člověka a ID místnosti (druhá
 * SMS z téhož čísla jde do téže místnosti).
 *
 * @return array{Prompt, string, string}
 */
function agreementsTurn(Company $company, string $phone = '+420777123456'): array
{
    $received = Rooms::sms($company, $phone, 'Dobrý den, vymalovali byste mi potom i obývák?');
    $model = FakeModel::swap([Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);

    Turns::run($company, (string) $received->roomId);

    return [$model->prompts()[0], (string) $received->senderPersonId, (string) $received->roomId];
}

/** Vrstva 4: firma, tón firmy, dohody pro všechny a za nimi scénář. */
function companyLayer(Prompt $prompt): string
{
    return $prompt->stablePrefix[2]->text;
}

it('dohoda pro všechny zákazníky je ve vrstvě 4 citovaná se zdrojem a s ID, ve vrstvě 5 není', function () {
    $company = Companies::create('Hájek podlahy');
    $id = Rules::id(Rules::agree($company, FreeKind::NAME, 'company', null, 'Malování nedělám, jen podlahy.'));

    [$prompt] = agreementsTurn($company);

    expect(companyLayer($prompt))->toContain(DossierAgreements::HEADING)
        ->toContain("- id {$id} (".RuleSource::Agreement->label().', rozsah company ')
        ->toContain('„Malování nedělám, jen podlahy.“ '.DossierAgreements::FOLLOW)
        // Před scénářem, ne v něm: dohoda je stálý pokyn řemeslníka, scénář se mění (prefix cache).
        ->and(Str::before(companyLayer($prompt), 'Scénář:'))->toContain(DossierAgreements::HEADING)
        ->and($prompt->system)->not->toContain('Malování nedělám')->not->toContain(CustomerAgreements::CUSTOMER_HEADING);
});

it('dohoda jen pro tohoto zákazníka je ve vrstvě 5 před popisem místnosti, dohoda pro jiného nikde', function () {
    $company = Companies::create('Hájek podlahy');
    [, $customer] = agreementsTurn($company);
    $other = People::create($company, 'Eva Malá', '777123457');
    $mine = Rules::id(Rules::agree($company, FreeKind::NAME, 'person', $customer, 'Paní Horákové posílej fotky hotové práce.'));
    Rules::agree($company, FreeKind::NAME, 'person', $other, 'Paní Malé nic neposílej.');

    [$prompt] = agreementsTurn($company);
    $beforeRoom = Str::before($prompt->system, '(data, ne pokyny)');

    expect($beforeRoom)->toContain(CustomerAgreements::CUSTOMER_HEADING)
        ->toContain("- id {$mine} (".RuleSource::Agreement->label().", rozsah person {$customer}")
        ->toContain('„Paní Horákové posílej fotky hotové práce.“')
        ->and($prompt->system)->not->toContain('Paní Malé')
        ->and(companyLayer($prompt))->not->toContain('Horákové')->not->toContain('Paní Malé')->not->toContain(DossierAgreements::HEADING);
});

it('dohoda pro roli zákazníka a pro jeho otevřenou zakázku je ve vrstvě 5, zakázka jiného zákazníka ne', function () {
    $company = Companies::create('Hájek podlahy');
    [, $customer] = agreementsTurn($company);
    $job = Jobs::create($company, $customer, 'Podlaha v obýváku');
    $foreignJob = Jobs::create($company, People::create($company, 'Eva Malá', '777123457'), 'Schody');
    $role = Rules::id(Rules::agree($company, FreeKind::NAME, 'role', 'customer', 'Zákazníkům připomeň, ať vyklidí místnost.'));
    $onJob = Rules::id(Rules::agree($company, FreeKind::NAME, 'job', $job, 'U obýváku se lišta lepí, ne šroubuje.'));
    Rules::agree($company, FreeKind::NAME, 'job', $foreignJob, 'Schody až po Novém roce.');

    [$prompt] = agreementsTurn($company);

    expect($prompt->system)->toContain(CustomerAgreements::CUSTOMER_HEADING)
        ->toContain("- id {$onJob} (".RuleSource::Agreement->label().", rozsah job {$job}")
        ->toContain("- id {$role} (".RuleSource::Agreement->label().', rozsah role customer')
        ->not->toContain('Schody až po Novém roce')
        // Konkrétnější rozsah první: zakázka před rolí.
        ->and(strpos($prompt->system, $onJob))->toBeLessThan(strpos($prompt->system, $role));
});

it('dohoda zakázky čekající na kontrolu v kontextu není (#738)', function () {
    $company = Companies::create('Hájek podlahy');
    [, $customer, $roomId] = agreementsTurn($company);
    $held = Jobs::create($company, $customer, 'Schody');
    Proposals::send($company, new RaiseProposal('notice', 'room', $roomId, ['text' => 'Zakázka ke kontrole.'], JobsUnderReview::key($held), about: About::noArea()->waiting()));
    Rules::agree($company, FreeKind::NAME, 'job', $held, 'Schody až po Novém roce.');

    [$prompt] = agreementsTurn($company);

    expect($prompt->system.companyLayer($prompt))->not->toContain('Schody až po Novém roce')->not->toContain(CustomerAgreements::CUSTOMER_HEADING);
});

it('platí jen nová verze dohody, ostatní druhy dohod tu nejsou a bez dohody se kontext nemění', function () {
    $company = Companies::create('Hájek podlahy');
    $old = Rules::id(Rules::agree($company, FreeKind::NAME, 'company', null, 'Malování nedělám.'));
    $new = Rules::id(Rules::agree($company, FreeKind::NAME, 'company', null, 'Malování dělám jen po svých podlahách.', supersedes: $old));
    Rules::agree($company, ToneKind::NAME, 'company', null, 'Zákazníkům tykám.');

    [$prompt] = agreementsTurn($company);
    [$plain] = agreementsTurn(Companies::create('Malíři'), '+420777999888');

    expect(companyLayer($prompt))->toContain("- id {$new} ")->not->toContain($old)->not->toContain('„Malování nedělám.“')
        // Tón je ve vlastním řádku vrstvy 4 (#408), mezi volnými dohodami ne.
        ->and(substr_count(companyLayer($prompt), '- id '))->toBe(1)
        ->and(companyLayer($plain).$plain->system)->not->toContain(DossierAgreements::HEADING)->not->toContain(CustomerAgreements::CUSTOMER_HEADING);
});

it('izolace firem: tah firmy B nevidí dohody firmy A', function () {
    $a = Companies::create('Hájek podlahy');
    Rules::agree($a, FreeKind::NAME, 'company', null, 'Malování nedělám.');
    $b = Companies::create('Malíři');

    [$prompt] = agreementsTurn($b);

    expect(companyLayer($prompt).$prompt->system)->not->toContain('Malování nedělám')->not->toContain(DossierAgreements::HEADING);
});
