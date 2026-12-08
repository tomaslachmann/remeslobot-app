<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Company\Company;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\AddPersonRole;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Actions\RemovePersonIdentifier;
use App\Domain\People\Actions\RemovePersonRole;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\ReplyMode;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;

/*
 * Šev 1 (#1113, D2): zápis modulu lidí přes ID sloučeného člověka se odmítne kódem `person_merged`
 * a nepřesměruje se. Odmítnutí nese výsledného člověka; na sloučeném ani výsledném se nic nezmění.
 */

/** @return array{0: Company, 1: string, 2: string} firma, sloučený a výsledný člověk */
function writesMergedPair(): array
{
    $company = Companies::create('Hájek podlahy');
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana H.', '+420777000222');
    People::merge($company, $from, $into);

    return [$company, $from, $into];
}

/** Stav lidí, který by zápis změnil: řádky, identifikátory, role a události. */
function writesSnapshot(Company $company, string ...$personIds): array
{
    $people = array_map(fn (string $id) => People::load($company, $id), $personIds);

    return [array_map(fn (array $loaded) => [$loaded['person']->attributesToArray(), $loaded['identifiers'], $loaded['roles']], $people), count(People::events($company))];
}

$forms = ['short_name' => 'Jana', 'initial' => 'J', 'genitive' => 'Jany', 'dative' => 'Janě', 'accusative' => 'Janu', 'instrumental' => 'Janou'];

it('zápis lidí přes ID sloučeného se odmítne jako sloučený a nic nezmění', function (Closure $action) {
    [$company, $from, $into] = writesMergedPair();
    $before = writesSnapshot($company, $from, $into);

    $result = People::run($company, $action(strtoupper($from)));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode(''))->toBe(UnmergedPerson::MERGED)
        ->and($result->data['person_id'])->toBe($into)
        ->and(writesSnapshot($company, $from, $into))->toBe($before);
})->with([
    'identifikátor' => [fn (string $id) => new AddPersonIdentifier($id, 'phone', '+420777000999')],
    'role' => [fn (string $id) => new AddPersonRole($id, PersonRole::Shop)],
    'odebrání identifikátoru' => [fn (string $id) => new RemovePersonIdentifier($id, 'phone', '+420777000999')],
    'odebrání role' => [fn (string $id) => new RemovePersonRole($id, PersonRole::Customer)],
    'jméno' => [fn (string $id) => new NamePerson($id, 'Jana Nováková', $forms)],
    'tvary jména' => [fn (string $id) => new RecordPersonNameForms($id, $forms)],
    'neověřený kontakt' => [fn (string $id) => new RecordUnverifiedContact($id, null, ['email' => 'jana@example.com'])],
    'zákaz kontaktu' => [fn (string $id) => new SetContactRefusal($id, true)],
    'mluvím jen já' => [fn (string $id) => new SetReplyMode($id, ReplyMode::Silent)],
    'fakturační údaje' => [fn (string $id) => new SetPersonBillingDetails($id, null, null, '08812349', null, 1)],
]);

it('výsledný člověk zápis přijme', function () {
    [$company, , $into] = writesMergedPair();

    expect(People::run($company, new SetContactRefusal($into, true))->ok())->toBeTrue();
});

it('zákazníkem akce se sloučeným je výsledný: Bára v rozsahu výsledného dostane odmítnutí sloučeného, ne cizího zákazníka', function () {
    [$company, $from, $into] = writesMergedPair();
    $member = Companies::user();
    Companies::addMember($company, $member);
    $assistant = Actor::assistantFor($company->id, $member->id)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, $into, true));
    $action = new SetContactRefusal(strtoupper($from), true);

    $result = CompanyActions::run($company, $action, actor: $assistant);

    expect(CompanyContext::run($company->id, fn () => $action->customerId()))->toBe($into)
        ->and($result->rejectionCode(''))->toBe(UnmergedPerson::MERGED);
});

it('sdílený zámek pro odkaz sloučeného odmítne a výsledného vrátí', function () {
    [$company, $from, $into] = writesMergedPair();
    $share = fn (string $id) => CompanyContext::run($company->id, fn () => UnmergedPerson::share($id)->id);

    expect(fn () => $share($from))->toThrow(fn (Rejection $rejection) => expect([$rejection->reasonCode, $rejection->data])->toBe([UnmergedPerson::MERGED, ['person_id' => $into]]))
        ->and($share(strtoupper($into)))->toBe($into);
});
