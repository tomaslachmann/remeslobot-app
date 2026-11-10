<?php

use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Poznámka od zákazníka a paměť (#873, CONTEXT: Paměť): co si má Bára podle zákazníka pamatovat,
 * je jen návrh paměti. Paměť vznikne, až když řemeslník zvolí „Zapamatovat“: o člověku, kterého
 * se otázka týká, s původem „od zákazníka“. „Zahodit“ ani odpověď vlastními slovy nic nezapíšou.
 * Odpověď vyřizuje exekutor z logu událostí, proto bez obalující transakce.
 */

uses(CleanDatabase::class);

/** Poznámka od zákazníka čekající u řemeslníka v místnosti `$roomId`; vrátí ID otázky. */
function customerNoteQuestion(Company $company, string $roomId, string $text = 'Zvoňte dvakrát, máme psa.'): string
{
    return Proposals::id(Proposals::raise($company, 'question', ['kind' => 'customer_note', 'text' => $text], $roomId));
}

/** Řemeslník na poznámku odpoví a exekutor odpověď vyřídí; vrátí ID řemeslníka. */
function answerCustomerNote(Company $company, string $questionId, array $answer): string
{
    $user = Proposals::tradesman($company);
    Proposals::answer($company, $user, $questionId, $answer);
    app(EventConsumers::class)->run();

    return $user;
}

/**
 * Všechno, co si Bára ve firmě pamatuje.
 *
 * @return list<array<string, mixed>>
 */
function customerNoteMemories(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('memories')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all());
}

it('po „Zapamatovat“ si Bára slova zákazníka pamatuje jako fakt o něm, s původem od zákazníka a odkazem na otázku', function () {
    $a = Companies::create('Hájek instalatérství');
    $b = Companies::create('Dvořák podlahy');
    $room = Proposals::room($a);
    $person = Rooms::room($a, $room)->person_id;
    $question = customerNoteQuestion($a, $room);

    $user = answerCustomerNote($a, $question, ['option' => 'remember']);
    [$memory] = customerNoteMemories($a);
    $writer = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('id', $memory['invocation_id'])->first());

    expect(customerNoteMemories($a))->toHaveCount(1)
        ->and($person)->not->toBeNull()
        ->and($memory)->toMatchArray([
            'subject_type' => 'person', 'person_id' => $person, 'job_id' => null, 'user_id' => null,
            'kind' => 'fact', 'text' => 'Zvoňte dvakrát, máme psa.', 'origin' => 'from_customer', 'origin_ref' => $question,
            'forgotten_at' => null, 'supersedes_id' => null,
        ])
        ->and($writer)->actor_kind->toBe('tradesman')->actor_id->toBe($user)->idempotency_key->toBe("proposal:{$question}:command")
        ->and(CompanyActions::events($a, 'memory.'))->toBe([['type' => 'memory.remembered', 'aggregate_id' => $memory['id'], 'payload' => ['kind' => 'fact', 'about' => 'person', 'origin' => 'from_customer', 'supersedes_id' => null]]])
        ->and(Proposals::load($a, $question)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(Memories::count($b))->toBe(0);
});

it('bez „Zapamatovat“ si Bára z poznámky nic nepamatuje', function (array $answer) {
    $a = Companies::create('Hájek instalatérství');
    $question = customerNoteQuestion($a, Proposals::room($a));

    answerCustomerNote($a, $question, $answer);

    expect(Memories::count($a))->toBe(0)
        ->and(Proposals::load($a, $question)->outcome)->toBe(SettlementOutcome::Answered);
})->with([
    'Zahodit' => [['option' => 'discard']],
    'vlastními slovy' => [['text' => 'Jen u Nováků.']],
]);

it('dokud řemeslník neodpoví, paměť nevznikne', function () {
    $a = Companies::create('Hájek instalatérství');
    customerNoteQuestion($a, Proposals::room($a));

    app(EventConsumers::class)->run();

    expect(Memories::count($a))->toBe(0);
});

it('poznámka z místnosti bez člověka se nezapamatuje a otázka skončí neprovedeno', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1')->roomId;
    $question = customerNoteQuestion($a, $room);

    answerCustomerNote($a, $question, ['option' => 'remember']);
    $rejected = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('idempotency_key', "proposal:{$question}:command")->sole());

    expect(Rooms::room($a, $room)->person_id)->toBeNull()
        ->and(Memories::count($a))->toBe(0)
        ->and($rejected->outcome)->toBe('rejected')
        ->and(json_decode($rejected->result, true)['code'] ?? null)->toBe('invalid_subject')
        ->and(Proposals::load($a, $question)->outcome)->toBe(SettlementOutcome::Failed);
});

it('poznámku z místnosti skrytého čísla, kterou řemeslník mezitím přiřadil člověku, si Bára zapamatuje o něm', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1')->roomId;
    $question = customerNoteQuestion($a, $room);
    $jana = People::create($a, 'Jana', '+420731000111');
    CompanyActions::run($a, new AssignRoom($room, $jana));

    answerCustomerNote($a, $question, ['option' => 'remember']);

    expect(customerNoteMemories($a))->toHaveCount(1)
        ->and(customerNoteMemories($a)[0])->toMatchArray(['subject_type' => 'person', 'person_id' => $jana, 'origin' => 'from_customer', 'origin_ref' => $question])
        ->and(Proposals::load($a, $question)->outcome)->toBe(SettlementOutcome::Answered);
});
