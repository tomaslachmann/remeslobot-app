<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Crystallization\CrystallizationServiceProvider;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Stabilizer;
use App\Domain\Events\EventConsumers;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanySpends;
use Tests\Support\Crystallization\DictationRun;
use Tests\Support\Crystallization\FakeBlockCommand;
use Tests\Support\Crystallization\FakeSentenceKind;
use Tests\Support\Dictation\DictationApi;
use Tests\Support\Dictation\DictationReplies;
use Tests\Support\PriceList;
use Tests\Support\Proposals;

/*
 * Šev 4: hotový blok jako návrh ke schválení (#269, ADR 0042, návrh §3.1). Po konci diktátu bez
 * otázek převede modul druhu věty blok na odložený příkaz a parťák ho navrhne řemeslníkovi, který
 * diktoval, v jeho rozhovoru; nic se neprovede bez souhlasu. Testovací druh věty registrovaný jen
 * v testu projde okny, stabilizátorem i návrhem beze změny jádra. Model je fake; exekutor je
 * konzument logu, proto se skutečným commitem.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    app()->tag([FakeSentenceKind::class], CrystallizationServiceProvider::SENTENCE_KINDS);
    app()->tag([FakeBlockCommand::class], ProposalsServiceProvider::COMMANDS);
    foreach ([SentenceKinds::class, Stabilizer::class, DeferredCommands::class, ProposalTypes::class] as $registry) {
        app()->forgetInstance($registry);
    }
    FakeBlockCommand::$executed = [];
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    $this->company = Companies::find($this->companyId);
});

/** Hodnota slotu testovacího druhu (text). */
function fakeSaid(string $said): array
{
    return DictationRun::value($said)->data;
}

/**
 * Diktát testovacího druhu: Router, okno se změnami `$changes` a konec s finálním průchodem beze změn.
 * Vrátí ID diktátu a odpověď konce.
 *
 * @param  list<array{slot: string, value: array<string, mixed>}>  $changes
 * @return array{string, TestResponse<Response>}
 */
function fakeDictation(object $test, array $changes): array
{
    FakeModel::swap([DictationReplies::router(FakeSentenceKind::NAME, null), DictationReplies::withRows(FakeSentenceKind::NAME, ['changes' => $changes]), DictationReplies::withRows(FakeSentenceKind::NAME)]);
    $id = DictationApi::started($test, $test->token, $test->companyId);
    DictationApi::window($test, $test->token, $test->companyId, $id, 1, ['Novákovi'])->assertJsonPath('outcome', 'processed');
    DictationApi::window($test, $test->token, $test->companyId, $id, 2, ['Novákovi', 'dvě hodiny'])->assertJsonPath('outcome', 'processed');

    return [$id, DictationApi::finish($test, $test->token, $test->companyId, $id)->assertOk()];
}

/** @return list<Proposal> návrhy firmy */
function dictationProposals(string $companyId): array
{
    return CompanyContext::run($companyId, fn () => Proposal::query()->orderBy('created_at')->get()->all());
}

it('testovací druh věty projde okny, stabilizátorem i návrhem: hotový blok je schválení v rozhovoru diktujícího a provede se až po souhlasu', function () {
    [, $finished] = fakeDictation($this, [['slot' => 'who', 'value' => fakeSaid('Novák')], ['slot' => 'quantity', 'value' => fakeSaid('2')]]);

    $finished->assertJson(['finished' => true, 'questions' => []]);
    $proposal = Proposals::load($this->company, (string) $finished->json('proposal_id'));

    expect($proposal)
        ->type->toBe('approval')
        ->subject_type->toBe('conversation')
        ->subject_id->toBe(strtolower($this->userId))
        ->status->toBe(ProposalStatus::Pending)
        ->requires_signature->toBeFalse()
        ->idempotency_key->toBe("dictation:{$finished->json('id')}:proposal")
        // jsonb pořadí klíčů nedrží.
        ->and($proposal->payload)->toEqual(['command' => ['type' => FakeBlockCommand::NAME, 'input' => ['who' => fakeSaid('Novák'), 'quantity' => fakeSaid('2'), 'price' => null]]]);

    app(EventConsumers::class)->run();
    expect(FakeBlockCommand::$executed)->toBe([]);

    Proposals::answer($this->company, $this->userId, $proposal->id, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    expect(FakeBlockCommand::$executed)->toEqual([['who' => fakeSaid('Novák'), 'quantity' => fakeSaid('2'), 'price' => null]]);
});

it('opakovaný konec vrátí tentýž návrh a druhý nezaloží', function () {
    [$id, $finished] = fakeDictation($this, [['slot' => 'who', 'value' => fakeSaid('Novák')]]);

    $again = DictationApi::finish($this, $this->token, $this->companyId, $id)->assertOk();

    expect($again->json('proposal_id'))->toBe($finished->json('proposal_id'))->not->toBeNull()
        ->and(dictationProposals($this->companyId))->toHaveCount(1);
});

it('dokud zbývá otázka po domluvení, návrh nevznikne', function () {
    [, $finished] = fakeDictation($this, [['slot' => 'who', 'value' => fakeSaid(FakeSentenceKind::IMPLAUSIBLE)]]);

    expect($finished->json('questions'))->toHaveCount(1)
        ->and($finished->json('proposal_id'))->toBeNull()
        ->and(dictationProposals($this->companyId))->toBe([]);
});

it('běžící diktát návrh nemá', function () {
    FakeModel::swap([DictationReplies::router(FakeSentenceKind::NAME, null)]);
    $id = DictationApi::started($this, $this->token, $this->companyId);

    DictationApi::window($this, $this->token, $this->companyId, $id, 1, ['Novákovi'])->assertOk()->assertJson(['finished' => false, 'proposal_id' => null]);
});

it('nad měkkým stropem dokončí blok jen finální průchod a hotový blok jde ke schválení', function () {
    $model = FakeModel::swap([DictationReplies::router(FakeSentenceKind::NAME, null)]);
    $id = DictationApi::started($this, $this->token, $this->companyId);
    DictationApi::window($this, $this->token, $this->companyId, $id, 1, ['Novákovi'])->assertJsonPath('outcome', 'processed');
    CompanySpends::spentToday($this->company, 100);

    DictationApi::window($this, $this->token, $this->companyId, $id, 2, ['Novákovi', 'dvě hodiny'])->assertJson(['outcome' => 'not_live', 'live' => false]);
    $model->push(DictationReplies::withRows(FakeSentenceKind::NAME, ['changes' => [['slot' => 'who', 'value' => fakeSaid('Novák')]]]));
    $finished = DictationApi::finish($this, $this->token, $this->companyId, $id)->assertOk();

    expect($model->prompts())->toHaveCount(2)
        ->and(Proposals::load($this->company, (string) $finished->json('proposal_id'))->payload['command']['input']['who'])->toBe(fakeSaid('Novák'));
});

/**
 * Diktát položky ceníku s jedním řádkem `$values` (pole → hodnota). Vrátí odpověď konce.
 *
 * @param  array<string, array<string, mixed>>  $values
 */
function itemDictation(object $test, array $values): TestResponse
{
    $row = ['tmp_id' => 't1', 'values' => array_map(fn (string $field, array $value) => ['field' => $field, 'value' => $value], array_keys($values), $values)];
    FakeModel::swap([DictationReplies::router('item', null), DictationReplies::withRows('item', ['new_rows' => [$row]]), DictationReplies::withRows('item')]);
    $id = DictationApi::started($test, $test->token, $test->companyId);
    DictationApi::window($test, $test->token, $test->companyId, $id, 1, ['vinyl'])->assertJsonPath('outcome', 'processed');
    DictationApi::window($test, $test->token, $test->companyId, $id, 2, ['vinyl', 'za tři sta osmdesát za metr'])->assertJsonPath('outcome', 'processed');

    return DictationApi::finish($test, $test->token, $test->companyId, $id)->assertOk();
}

/** @return array{kind: string, amount: int, relation: string} */
function itemPrice(int $amount): array
{
    return ['kind' => 'price', 'amount' => $amount, 'relation' => 'per_unit'];
}

describe('položka ceníku', function () {
    beforeEach(function () {
        PriceList::acceptSignatures();
        $this->itemId = PriceList::confirmedItem($this->company);
        $this->item = ['kind' => 'item', 'item_id' => $this->itemId, 'said_name' => 'vinyl'];
    });

    it('nová cena existující položky je návrh „Změň ceník“ s podpisem a textem ze vstupu; ceník se sám nezmění', function () {
        $finished = itemDictation($this, ['item' => $this->item, 'unit' => ['kind' => 'unit', 'value' => 'square_metre'], 'price' => itemPrice(38000)]);
        $proposal = Proposals::load($this->company, (string) $finished->json('proposal_id'));

        expect($proposal->requires_signature)->toBeTrue()
            ->and($proposal->payload)->toEqual([
                'text' => 'Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?',
                'command' => ['type' => 'change_price_list_item_price', 'input' => ['item_id' => $this->itemId, 'expected_version' => 2, 'unit_price' => 38000, 'origin' => PriceListItemOrigin::Dictation->value]],
            ])
            ->and(PriceList::load($this->company, $this->itemId)->unit_price)->toBe(35000);
    });

    it('blok bez změny ceny, s jinou jednotkou nebo s volnou položkou návrh nemá', function (Closure $values) {
        $finished = itemDictation($this, $values($this->item));

        expect($finished->json('proposal_id'))->toBeNull()
            ->and(dictationProposals($this->companyId))->toBe([]);
    })->with([
        'stejná cena jako v ceníku' => [fn (array $item) => ['item' => $item, 'price' => itemPrice(35000)]],
        'jiná jednotka' => [fn (array $item) => ['item' => $item, 'unit' => ['kind' => 'unit', 'value' => 'piece'], 'price' => itemPrice(38000)]],
        'volná položka' => [fn (array $item) => ['item' => ['kind' => 'free_item', 'said_name' => 'lišta'], 'price' => itemPrice(4000)]],
    ]);
});

it('druh věty bez příkazu (faktura) návrh nemá', function () {
    FakeModel::swap([DictationReplies::router('invoice', ['kind' => 'new_person', 'said' => 'Novák']), DictationReplies::invoice()]);
    $id = DictationApi::started($this, $this->token, $this->companyId);
    DictationApi::window($this, $this->token, $this->companyId, $id, 1, ['faktura Novákovi'])->assertJsonPath('outcome', 'processed');

    DictationApi::finish($this, $this->token, $this->companyId, $id)->assertOk()->assertJson(['finished' => true, 'proposal_id' => null]);
    expect(dictationProposals($this->companyId))->toBe([]);
});
