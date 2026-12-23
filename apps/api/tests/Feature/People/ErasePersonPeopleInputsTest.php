<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\Company;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Actions\RemovePersonIdentifier;
use App\Domain\People\Actions\ResolveSender;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Actions\SetSignedPersonBillingDetails;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\PersonalData;

/*
 * Šev 1 (#1570, díl „lidé“): redakce vstupů a výsledků příkazů, které zapsaly jméno, kontakty a fakturační údaje člověka.
 *
 * | Záznam příkazu | Po výmazu člověka |
 * |---|---|
 * | jméno, tvary jména, oslovení, kontakty, fakturační údaje ve vstupu, i u sloučeného a u odmítnutého pokusu | pole `null` |
 * | výsledek pojmenování (`before`, `after`) a kontaktu od zákazníka (`previous_name`, `added`) | pole `null` |
 * | pokus zapsat jeho číslo jinému člověku (`identifier_taken`) | pole `null` |
 * | odmítnuté založení, ze kterého nikdo nevznikl | pole `null`, i když patřilo někomu jinému |
 * | ID, druh kontaktu, role, verze, výsledek a důvod | beze změny |
 * | příkazy k jinému člověku, jiná firma | beze změny |
 */

const PEOPLE_INPUT_COMMANDS = [
    CreatePerson::class, ResolveSender::class, NamePerson::class, RecordPersonNameForms::class, AddPersonIdentifier::class, RemovePersonIdentifier::class,
    RecordUnverifiedContact::class, SetPersonBillingDetails::class, SetSignedPersonBillingDetails::class,
];

/** @return array<string, array{type: string, input: array<string, mixed>, outcome: string, result: array<string, mixed>, reason: mixed}> */
function peopleInvocations(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->whereIn('command_type', PEOPLE_INPUT_COMMANDS)->orderBy('id')->get()
        ->mapWithKeys(fn (object $row) => [$row->id => [
            'type' => $row->command_type, 'input' => json_decode($row->input, true), 'outcome' => $row->outcome, 'result' => json_decode($row->result, true), 'reason' => $row->reason,
        ]])->all());
}

/** @return array<string, string> tvary příjmení, jak je dodá model */
function surnameForms(string $surname): array
{
    return ['short_name' => $surname, 'initial' => mb_substr($surname, 0, 1), 'genitive' => $surname, 'dative' => $surname, 'accusative' => $surname, 'instrumental' => $surname];
}

/** Člověk ze zprávy z čísla `$phone`, kterého pojmenoval každý příkaz modulu lidí s osobním údajem. */
function namedByEveryCommand(Company $company, string $surname, string $phone, string $email): string
{
    $id = People::messageFrom($company, $phone);
    $sender = CompanyContext::run($company->id, fn () => (string) DB::table('person_identifiers')->where('person_id', $id)->value('id'));
    $version = fn (): int => People::load($company, $id)['person']->version;
    $billing = fn () => SetPersonBillingDetails::withoutSignature($id, "{$surname} interiéry", new BusinessAddress('Lipová', '12', 'Kolín', '28002', 'CZ'), null, 'CZ7801011234', $version());
    foreach ([
        fn () => new RecordUnverifiedContact($id, "Jana {$surname}", ['email' => $email], $sender),
        fn () => new RecordPersonNameForms($id, surnameForms($surname)),
        fn () => new NamePerson($id, "Jana {$surname}", surnameForms($surname), "paní {$surname}"),
        fn () => new RecordUnverifiedContact($id, "Johana {$surname}", [], $sender, true),
        fn () => new AddPersonIdentifier($id, 'email', "druhy.{$email}"),
        fn () => new RemovePersonIdentifier($id, 'email', "druhy.{$email}"),
        $billing,
    ] as $action) {
        $command = $action();
        $result = People::run($company, $command);
        expect($result->ok())->toBeTrue($command::class.': '.($result->reason ?? ''));
    }
    // Karta se změnou údajů bez platného podpisu: neprovede se, vstup ale nese totéž.
    $approved = new ApprovedCommand($company->id, (string) Str::uuid7(), (string) Str::uuid7(), hash('sha256', 'karta'), new SubjectRef('room', (string) Str::uuid7()), [], ['decision' => 'approve'], 'klic');
    expect(CompanyActions::run($company, SetSignedPersonBillingDetails::fromApproved($approved, $billing()), actor: Actor::tradesman($company->id, (string) Str::uuid7()))->outcome)->toBe(Outcome::RejectedSignature);

    return $id;
}

function eraseForPeopleInputs(Company $company, string $personId): void
{
    $result = CompanyActions::run($company, new ErasePerson($personId), actor: Actor::tradesman($company->id, (string) Str::uuid7()));

    expect($result->ok())->toBeTrue($result->reason ?? '');
}

it('vstupy ani výsledky příkazů nenesou jméno, kontakt ani fakturační údaje vymazaného a sloučeného, záznamy jiných zůstanou', function () {
    [$a, $b] = Companies::two();
    $from = namedByEveryCommand($a, 'Horáková', '+420777000111', 'horakova@example.cz');
    $into = People::create($a, 'Jana Horáková', '+420777000222');
    $theirOwn = peopleInvocations($a);
    namedByEveryCommand($a, 'Malá', '+420777000333', 'mala@example.cz');
    People::create($a, 'Eva Malá', '+420777000444');
    namedByEveryCommand($b, 'Horáková', '+420777000111', 'horakova@example.cz');
    People::merge($a, $from, $into);
    $before = peopleInvocations($a);
    $theirs = peopleInvocations($b);
    $needles = ['Horáková', 'Johana', '+420777000111', '+420777000222', 'horakova@example.cz', 'druhy.horakova@example.cz', 'CZ7801011234', 'Lipová'];
    expect(array_values(array_diff($needles, PersonalData::found($theirOwn, $needles))))->toBe([]);

    eraseForPeopleInputs($a, $into);

    $after = peopleInvocations($a);
    $redacted = array_intersect_key($after, $theirOwn);
    expect(PersonalData::found($redacted, $needles))->toBe([])
        ->and(array_diff_key($after, $theirOwn))->toBe(array_diff_key($before, $theirOwn))
        ->and(peopleInvocations($b))->toBe($theirs)
        ->and(array_unique(array_column($redacted, 'type')))->toHaveCount(count(PEOPLE_INPUT_COMMANDS));
    foreach ($redacted as $id => $invocation) {
        $personal = array_flip($invocation['type']::personalInput());
        // Zbytek vstupu, výsledek i důvod zůstávají jako auditní stopa.
        expect(array_filter(array_intersect_key($invocation['input'], $personal), fn (mixed $value) => $value !== null))->toBe([])
            ->and(array_diff_key($invocation['input'], $personal))->toBe(array_diff_key($before[$id]['input'], $personal))
            ->and([$invocation['outcome'], $invocation['reason'], array_keys($invocation['result'])])->toBe([$before[$id]['outcome'], $before[$id]['reason'], array_keys($before[$id]['result'])]);
    }
    $results = fn (string $type) => array_values(array_column(array_filter($redacted, fn (array $invocation) => $invocation['type'] === $type), 'result'));
    expect($results(NamePerson::class)[0])->toMatchArray(['before' => null, 'after' => null])
        ->and($results(RecordUnverifiedContact::class)[1])->toMatchArray(['named' => true, 'previous_name' => null, 'added' => null]);
});

it('číslo vymazaného zmizí i z pokusu zapsat ho někomu jinému a z odmítnutého založení', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $other = People::create($a, 'Petr Malý', '+420777000333');
    $phone = fn (string $value) => [['type' => 'phone', 'value' => $value]];
    foreach ([
        [new AddPersonIdentifier($other, 'phone', '+420777000111'), 'identifier_taken'],
        [new CreatePerson('Jana H.', identifiers: $phone('+420777000111')), 'identifier_taken'],
        [new CreatePerson('Jana Horáková', forms: ['short_name' => 'Horáková']), 'invalid_name_forms'],
        [new AddPersonIdentifier($erased, 'phone', '+420777000333'), 'identifier_taken'],
        [new CreatePerson('Petr M.', identifiers: $phone('+420777000333')), 'identifier_taken'],
    ] as [$action, $code]) {
        expect(People::run($a, $action)->rejectionCode(''))->toBe($code);
    }
    $before = array_values(peopleInvocations($a));

    eraseForPeopleInputs($a, $erased);

    $after = array_values(peopleInvocations($a));
    $cleared = ['displayName' => null, 'identifiers' => null, 'forms' => null];
    expect(array_column($after, 'result'))->toBe(array_column($before, 'result'))
        ->and($after[0]['input'])->toMatchArray($cleared)
        ->and($after[1])->toBe($before[1])
        ->and($after[2]['input'])->toBe(['type' => 'phone', 'value' => null, 'personId' => $other])
        ->and($after[3]['input'])->toMatchArray($cleared)
        ->and($after[4]['input'])->toMatchArray($cleared)
        ->and($after[5]['input']['value'])->toBeNull()
        // Pokus o číslo jiného člověka patří jemu.
        ->and($after[6])->toBe($before[6]);
});
