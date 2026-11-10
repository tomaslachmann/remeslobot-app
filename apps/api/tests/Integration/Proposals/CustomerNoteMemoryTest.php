<?php

use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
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
 *
 * Když řemeslník nechá paměť z poznámky zapomenout (#907, zakladatel 9. 11. 2026: „Paměť a vstup
 * příkazu“, u poznámky od zákazníka i obsah návrhu), slova zákazníka zmizí i z otázky a ze
 * vstupu příkazu, který ji založil. Jiné otázky firmy a jejich vstupy zůstávají.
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

it('poznámka z místnosti bez člověka se nezapamatuje, otázka skončí neprovedeno a slova zákazníka nezůstanou ve vstupu žádného příkazu paměti', function () {
    $a = Companies::create('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($a, 'call-1')->roomId;
    $question = customerNoteQuestion($a, $room);

    answerCustomerNote($a, $question, ['option' => 'remember']);
    $step = CompanyContext::run($a->id, fn () => DB::table('assistant_steps')->where('proposal_id', $question)->where('deferred_command', 'remember_customer_note')->sole());

    expect(Rooms::room($a, $room)->person_id)->toBeNull()
        ->and(Memories::count($a))->toBe(0)
        ->and(Memories::inputs($a, RememberMemory::class))->toBe([])
        ->and(json_decode($step->result, true))->toEqual(['outcome' => 'rejected', 'reason' => 'Nevím, kdo to řekl, takže si to nemám ke komu zapamatovat.'])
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

/**
 * Vstupy příkazů založení návrhu ve firmě podle idempotenčního klíče a výsledku.
 *
 * @return list<array{key: string|null, outcome: string, input: mixed}>
 */
function customerNoteRaiseInputs(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('command_type', RaiseProposal::class)->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $row) => ['key' => $row->idempotency_key, 'outcome' => $row->outcome, 'input' => json_decode($row->input, true)])->all());
}

/** Všechno, co firma drží v otázkách, pamětech, záznamech příkazů, událostech a deníku, jako jeden text. */
function customerNoteTraces(Company $company): string
{
    return CompanyContext::run($company->id, fn () => (string) json_encode(
        array_map(fn (string $table) => DB::table($table)->get()->all(), ['proposals', 'memories', 'action_invocations', 'domain_events', 'assistant_steps']),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
    ));
}

it('po zapomenutí paměti z poznámky nejsou slova zákazníka v otázce, ve vstupu jejího založení ani jinde; otázka sama zůstává', function () {
    $a = Companies::create('Hájek instalatérství');
    $question = customerNoteQuestion($a, Proposals::room($a), 'Klíče jsou pod rohožkou.');
    answerCustomerNote($a, $question, ['option' => 'remember']);
    $before = Proposals::load($a, $question);
    $key = $before->idempotency_key;

    $forgotten = Memories::forget($a, customerNoteMemories($a)[0]['id']);
    $after = Proposals::load($a, $question);
    $raise = CompanyContext::run($a->id, fn () => DB::table('action_invocations')->where('command_type', RaiseProposal::class)->sole());

    expect($forgotten->ok())->toBeTrue()
        ->and($after->payload)->toBe(['kind' => 'customer_note', 'text' => ''])
        ->and($after->answer)->toBe(['option' => 'remember'])
        ->and($after->outcome)->toBe(SettlementOutcome::Answered)
        ->and($after->payload_hash)->toBe(hash('sha256', '{"kind":"customer_note","text":""}'))
        ->and(json_decode($raise->result, true))->toEqual(['status' => 'pending', 'proposal_id' => $question, 'payload_hash' => $after->payload_hash])
        ->and(customerNoteRaiseInputs($a))->toBe([['key' => $key, 'outcome' => 'ok', 'input' => []]])
        ->and(Memories::inputs($a, RememberMemory::class))->toBe([[]])
        ->and(customerNoteTraces($a))->not->toContain('rohožkou')->not->toContain($before->payload_hash);
});

it('poznámku se slovy zákazníka aplikace dostane, jen dokud čeká na odpověď; po „Zapamatovat“ ani po zapomenutí ji výpis návrhů nevrací, takže prázdný citát nemá odkud přijít', function () {
    $a = Companies::create('Hájek instalatérství');
    $question = customerNoteQuestion($a, Proposals::room($a), 'Klíče jsou pod rohožkou.');
    $listed = fn () => CompanyContext::run($a->id, fn () => array_map(fn (OpenProposal $open) => $open->proposal->payload, app(DomainProposals::class)->waiting()));
    $waiting = $listed();

    answerCustomerNote($a, $question, ['option' => 'remember']);
    $answered = $listed();
    Memories::forget($a, customerNoteMemories($a)[0]['id']);

    expect($waiting)->toBe([['kind' => 'customer_note', 'text' => 'Klíče jsou pod rohožkou.']])
        ->and($answered)->toBe([])
        ->and($listed())->toBe([])
        ->and(Proposals::load($a, $question)->payload)->toBe(['kind' => 'customer_note', 'text' => '']);
});

it('zapomenutí jedné poznámky nechá jiné otázky firmy, jejich vstupy i odmítnuté pokusy být', function () {
    $a = Companies::create('Hájek instalatérství');
    $question = customerNoteQuestion($a, Proposals::room($a), 'Klíče jsou pod rohožkou.');
    $other = customerNoteQuestion($a, Proposals::room($a, '+420602111222'), 'Ráno nevolat.');
    $text = Proposals::question($a, Proposals::room($a, '+420603222333'));
    $rejected = Proposals::raise($a, 'question', ['kind' => 'customer_note', 'text' => 'Bránu zavírat.', 'extra' => true], Proposals::room($a, '+420604333444'));
    answerCustomerNote($a, $question, ['option' => 'remember']);

    Memories::forget($a, customerNoteMemories($a)[0]['id']);
    $inputs = array_column(customerNoteRaiseInputs($a), 'input', 'outcome');

    expect($rejected->ok())->toBeFalse()
        ->and(Proposals::load($a, $other)->payload)->toBe(['kind' => 'customer_note', 'text' => 'Ráno nevolat.'])
        ->and(Proposals::load($a, $text)->payload['text'])->toBe('Kdy můžeš k Novákům?')
        ->and(array_map(fn (array $row) => $row['input']['payload']['text'] ?? null, customerNoteRaiseInputs($a)))->toBe([null, 'Ráno nevolat.', 'Kdy můžeš k Novákům?', 'Bránu zavírat.'])
        ->and($inputs['rejected']['payload'])->toBe(['kind' => 'customer_note', 'text' => 'Bránu zavírat.', 'extra' => true]);
});

it('zapomenutí vyprázdní i dřívější odmítnutý pokus o založení téže poznámky, odmítnutý pokus jiného návrhu ne', function () {
    $a = Companies::create('Hájek instalatérství');
    $question = customerNoteQuestion($a, Proposals::room($a), 'Klíče jsou pod rohožkou.');
    $key = Proposals::load($a, $question)->idempotency_key;
    // Odmítnutý pokus se stejným klíčem a vstupem (parťák tehdy jednal za člena, který zrovna nebyl aktivní) a cizí odmítnutý pokus.
    foreach ([$key => 'Klíče jsou pod rohožkou.', 'turn:other:1:0' => 'Bránu zavírat.'] as $attemptKey => $text) {
        CompanyActions::run($a, new InsertRow('action_invocations', [
            'id' => (string) Str::uuid7(), 'company_id' => $a->id, 'actor_kind' => 'assistant', 'command_type' => RaiseProposal::class, 'idempotency_key' => $attemptKey,
            'input' => json_encode(['payload' => ['kind' => 'customer_note', 'text' => $text]]), 'outcome' => 'rejected', 'created_at' => now(), 'updated_at' => now(),
        ]));
    }
    answerCustomerNote($a, $question, ['option' => 'remember']);

    Memories::forget($a, customerNoteMemories($a)[0]['id']);
    $inputs = customerNoteRaiseInputs($a);
    usort($inputs, fn (array $one, array $two) => [$one['key'], $one['outcome']] <=> [$two['key'], $two['outcome']]);

    expect($inputs)->toEqual([
        ['key' => $key, 'outcome' => 'ok', 'input' => []],
        ['key' => $key, 'outcome' => 'rejected', 'input' => []],
        ['key' => 'turn:other:1:0', 'outcome' => 'rejected', 'input' => ['payload' => ['kind' => 'customer_note', 'text' => 'Bránu zavírat.']]],
    ]);
});

it('zapomenutí opravené paměti vyprázdní i poznámku, ze které vzniklo původní znění', function () {
    $a = Companies::create('Hájek instalatérství');
    $question = customerNoteQuestion($a, Proposals::room($a), 'Klíče jsou pod rohožkou.');
    answerCustomerNote($a, $question, ['option' => 'remember']);
    $hash = Proposals::load($a, $question)->payload_hash;
    $fix = Memories::id(Memories::remember($a, 'Klíče jsou u sousedky.', supersedes: customerNoteMemories($a)[0]['id']));

    Memories::forget($a, $fix);

    expect(Proposals::load($a, $question)->payload)->toBe(['kind' => 'customer_note', 'text' => ''])
        ->and(customerNoteTraces($a))->not->toContain('rohožkou')->not->toContain('sousedky')->not->toContain($hash);
});

it('paměť, která se na poznámku jen odvolává, při zapomenutí cizí otázku nevyprázdní', function () {
    $a = Companies::create('Hájek instalatérství');
    $text = Proposals::question($a, Proposals::room($a));
    $memory = Memories::id(CompanyActions::run($a, new RememberMemory('none', null, 'fact', 'Zvonit dvakrát.', 'from_customer', $text), actor: Memories::tradesman($a)));

    Memories::forget($a, $memory);

    expect(Proposals::load($a, $text)->payload['text'])->toBe('Kdy můžeš k Novákům?')
        ->and(customerNoteRaiseInputs($a)[0]['input'])->not->toBe([]);
});
