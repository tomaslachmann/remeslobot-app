<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Crystallization\CrystallizationServiceProvider;
use App\Domain\Crystallization\Sentences\BlockProposal;
use App\Domain\Crystallization\Sentences\BlockWrite;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Stabilizer;
use App\Domain\Dictation\Dictation;
use App\Domain\Dictation\DictationLock;
use App\Domain\Dictation\Dictations;
use App\Domain\Dictation\Windows\IncomingSegment;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Locks\SharedLocks;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
use Tests\Support\Dictation\ItemDictations;
use Tests\Support\Dictation\PreviewBlocks;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\RiskActions;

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
    FakeBlockCommand::reset();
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
function fakeDictation(object $test, array $changes, int $status = 200): array
{
    FakeModel::swap([DictationReplies::router(FakeSentenceKind::NAME, null), DictationReplies::withRows(FakeSentenceKind::NAME, ['changes' => $changes]), DictationReplies::withRows(FakeSentenceKind::NAME)]);
    $id = DictationApi::started($test, $test->token, $test->companyId);
    DictationApi::window($test, $test->token, $test->companyId, $id, 1, ['Novákovi'])->assertJsonPath('outcome', 'processed');
    DictationApi::window($test, $test->token, $test->companyId, $id, 2, ['Novákovi', 'dvě hodiny'])->assertJsonPath('outcome', 'processed');

    return [$id, DictationApi::finish($test, $test->token, $test->companyId, $id)->assertStatus($status)];
}

/** @return list<Proposal> návrhy firmy */
function dictationProposals(string $companyId): array
{
    return CompanyContext::run($companyId, fn () => Proposal::query()->orderBy('created_at')->get()->all());
}

it('testovací druh věty projde okny, stabilizátorem i návrhem: hotový blok je schválení v rozhovoru diktujícího a provede se až po souhlasu', function () {
    [, $finished] = fakeDictation($this, [['slot' => 'who', 'value' => fakeSaid('Novák')], ['slot' => 'quantity', 'value' => fakeSaid('2')]]);

    $finished->assertJson(['finished' => true, 'questions' => []]);
    expect($finished->json('proposal_ids'))->toHaveCount(1);
    $proposal = Proposals::load($this->company, (string) $finished->json('proposal_ids.0'));

    expect($proposal)
        ->type->toBe('approval')
        ->subject_type->toBe('conversation')
        ->subject_id->toBe(strtolower($this->userId))
        ->status->toBe(ProposalStatus::Pending)
        ->requires_signature->toBeFalse()
        ->idempotency_key->toBe("dictation:{$finished->json('id')}:proposal:block")
        // jsonb pořadí klíčů nedrží.
        ->and($proposal->payload)->toEqual(['command' => ['type' => FakeBlockCommand::NAME, 'input' => ['who' => fakeSaid('Novák'), 'quantity' => fakeSaid('2'), 'price' => null]]]);

    app(EventConsumers::class)->run();
    expect(FakeBlockCommand::$executed)->toBe([]);

    Proposals::answer($this->company, $this->userId, $proposal->id, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    expect(FakeBlockCommand::$executed)->toEqual([['who' => fakeSaid('Novák'), 'quantity' => fakeSaid('2'), 'price' => null]]);
});

it('zápis před návrhy projde jen jako volná akce: akce, která má jít přes návrh, skončí nad stropem bez provedení i bez návrhu', function () {
    $results = [];
    RiskActions::$executed = [];
    app(SentenceKinds::class)->get(FakeSentenceKind::NAME)->writes = [new BlockWrite('commit', new CommitToCustomer, function (Result $result) use (&$results) {
        $results[] = $result;

        return new BlockProposal('commit', FakeBlockCommand::NAME, []);
    })];

    [$id] = fakeDictation($this, [['slot' => 'who', 'value' => fakeSaid('Novák')]]);

    $attempt = CompanyContext::run($this->companyId, fn () => DB::table('action_invocations')->where('command_type', CommitToCustomer::class)->sole());

    expect(RiskActions::$executed)->toBe([])
        ->and($attempt->outcome)->toBe('rejected')
        ->and(json_decode((string) $attempt->result, true)['code'] ?? null)->toBe(VerdictCeiling::ABOVE_CEILING)
        ->and($results)->toBe([])
        ->and(array_map(fn (Proposal $proposal) => $proposal->idempotency_key, dictationProposals($this->companyId)))->toBe(["dictation:{$id}:proposal:block"]);
});

it('opakovaný konec vrátí tentýž návrh a druhý nezaloží', function () {
    [$id, $finished] = fakeDictation($this, [['slot' => 'who', 'value' => fakeSaid('Novák')]]);

    $again = DictationApi::finish($this, $this->token, $this->companyId, $id)->assertOk();

    expect($again->json('proposal_ids'))->toBe($finished->json('proposal_ids'))->toHaveCount(1)
        ->and(dictationProposals($this->companyId))->toHaveCount(1);
});

it('když založení návrhu spadne, diktát je skončený bez návrhu a opakovaný konec návrh založí právě jednou', function () {
    FakeBlockCommand::$failOn = 1;
    [$id] = fakeDictation($this, [['slot' => 'who', 'value' => fakeSaid('Novák')]], 500);

    expect(CompanyContext::run($this->companyId, fn () => Dictation::query()->findOrFail($id)->finished()))->toBeTrue()
        ->and(dictationProposals($this->companyId))->toBe([]);

    $again = DictationApi::finish($this, $this->token, $this->companyId, $id)->assertOk();
    $third = DictationApi::finish($this, $this->token, $this->companyId, $id)->assertOk();

    expect($again->json('proposal_ids'))->toHaveCount(1)
        ->and($third->json('proposal_ids'))->toBe($again->json('proposal_ids'))
        ->and(dictationProposals($this->companyId))->toHaveCount(1);
});

it('pád po prvním ze dvou návrhů: opakovaný konec doplní druhý a první nezdvojí', function () {
    app()->bind(FakeSentenceKind::class, fn () => new FakeSentenceKind(proposals: 2));
    foreach ([SentenceKinds::class, Stabilizer::class] as $registry) {
        app()->forgetInstance($registry);
    }
    FakeBlockCommand::$failOn = 2;
    [$id] = fakeDictation($this, [['slot' => 'who', 'value' => fakeSaid('Novák')]], 500);

    expect(array_map(fn (Proposal $proposal) => $proposal->idempotency_key, dictationProposals($this->companyId)))->toBe(["dictation:{$id}:proposal:block"]);

    $again = DictationApi::finish($this, $this->token, $this->companyId, $id)->assertOk();
    $keys = fn (array $ids) => array_map(fn (string $proposal) => Proposals::load($this->company, $proposal)->idempotency_key, $ids);

    expect($keys($again->json('proposal_ids')))->toBe(["dictation:{$id}:proposal:block", "dictation:{$id}:proposal:block2"])
        ->and(dictationProposals($this->companyId))->toHaveCount(2);
});

it('souběžný konec testovacího druhu po vypršení zámku založí jednu sadu návrhů a oba konce vrátí tytéž', function () {
    $actor = Actor::tradesman($this->companyId, $this->userId);
    $dictations = app(Dictations::class);
    $id = $dictations->start($actor, (string) Str::uuid7())->id;
    $novak = DictationReplies::withRows(FakeSentenceKind::NAME, ['changes' => [['slot' => 'who', 'value' => fakeSaid('Novák')]]]);
    $inner = null;
    FakeModel::swap([
        DictationReplies::router(FakeSentenceKind::NAME, null),
        function () use (&$inner, $dictations, $actor, $id, $novak) {
            SharedLocks::lock(DictationLock::key($this->companyId, $id), 1)->forceRelease();
            $inner = $dictations->finish($actor, $id);

            return $novak;
        },
        $novak,
    ]);
    $dictations->window($actor, $id, 1, [new IncomingSegment('s1', 'Novákovi', 0, 900)]);

    $outer = $dictations->finish($actor, $id);

    expect($inner?->proposalIds)->toHaveCount(1)
        ->and($outer->proposalIds)->toBe($inner?->proposalIds)
        ->and(dictationProposals($this->companyId))->toHaveCount(1);
});

it('dokud zbývá otázka po domluvení, návrh nevznikne', function () {
    [, $finished] = fakeDictation($this, [['slot' => 'who', 'value' => fakeSaid(FakeSentenceKind::IMPLAUSIBLE)]]);

    expect($finished->json('questions'))->toHaveCount(1)
        ->and($finished->json('proposal_ids'))->toBe([])
        ->and(dictationProposals($this->companyId))->toBe([]);
});

it('běžící diktát návrh nemá', function () {
    FakeModel::swap([DictationReplies::router(FakeSentenceKind::NAME, null)]);
    $id = DictationApi::started($this, $this->token, $this->companyId);

    DictationApi::window($this, $this->token, $this->companyId, $id, 1, ['Novákovi'])->assertOk()->assertJson(['finished' => false, 'proposal_ids' => []]);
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
        ->and(Proposals::load($this->company, (string) $finished->json('proposal_ids.0'))->payload['command']['input']['who'])->toBe(fakeSaid('Novák'));
});

/**
 * Diktát položky ceníku s řádky `$rows`; řečená cena jiná než ceník je otázka, na kterou řemeslník
 * odpoví „změnit ceník“. Vrátí odpověď poslední odpovědi.
 *
 * @param  list<array<string, array<string, mixed>>>  $rows
 * @return TestResponse<Response>
 */
function itemChangeAnswered(object $test, array $rows): TestResponse
{
    $state = ItemDictations::finished($test, $test->token, $test->companyId, $rows);
    expect($state->json('proposal_ids'))->toBe([]);

    // Na každou otázku jednou: zvolená cena se znovu neptá, takže po odpovědích otázky nezůstanou.
    foreach ($state->json('questions') as $_) {
        $state = ItemDictations::choose($test, $test->token, $test->companyId, $state, 2)->assertOk();
    }

    return $state->assertJsonPath('questions', []);
}

describe('položka ceníku', function () {
    beforeEach(function () {
        PriceList::acceptSignatures();
        $this->itemId = PriceList::confirmedItem($this->company);
        $this->item = PreviewBlocks::listed($this->itemId, 'vinyl');
    });

    it('odpověď „změnit ceník“ je návrh „Změň ceník“ s podpisem a textem karty ze vstupu; ceník se sám nezmění', function () {
        $answered = itemChangeAnswered($this, [['item' => $this->item, 'unit' => ['kind' => 'unit', 'value' => 'square_metre'], 'price' => PreviewBlocks::price(38000)]]);
        $proposal = Proposals::load($this->company, (string) $answered->json('proposal_ids.0'));

        expect($answered->json('proposal_ids'))->toHaveCount(1)
            ->and($proposal->requires_signature)->toBeTrue()
            ->and($proposal->idempotency_key)->toBe("dictation:{$answered->json('id')}:proposal:r1")
            ->and($proposal->payload)->toEqual(['text' => 'Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?', 'command' => ItemDictations::change($this->itemId, 38000)])
            ->and(PriceList::load($this->company, $this->itemId)->unit_price)->toBe(35000);
    });

    it('každý řádek se zvolenou změnou ceníku je vlastní návrh, řádek beze změny otázku ani návrh nemá', function () {
        $skirting = PriceList::confirmedItem($this->company, 'Lišty', 4000);
        $tiles = PriceList::confirmedItem($this->company, 'Dlažba', 90000);

        $answered = itemChangeAnswered($this, [
            ['item' => $this->item, 'price' => PreviewBlocks::price(38000)],
            ['item' => PreviewBlocks::listed($tiles, 'dlažba'), 'price' => PreviewBlocks::price(90000)],
            ['item' => PreviewBlocks::listed($skirting, 'lišty'), 'price' => PreviewBlocks::price(4500)],
        ]);
        $proposals = array_map(fn (string $id) => Proposals::load($this->company, $id), $answered->json('proposal_ids'));

        expect(array_map(fn (Proposal $proposal) => $proposal->payload, $proposals))->toEqual([
            ['text' => 'Změnit v ceníku „Pokládka vinylu“ z 350 Kč na 380 Kč za m²?', 'command' => ItemDictations::change($this->itemId, 38000)],
            ['text' => 'Změnit v ceníku „Lišty“ z 40 Kč na 45 Kč za m²?', 'command' => ItemDictations::change($skirting, 4500)],
        ])
            ->and(array_map(fn (Proposal $proposal) => $proposal->idempotency_key, $proposals))->toBe(["dictation:{$answered->json('id')}:proposal:r1", "dictation:{$answered->json('id')}:proposal:r3"])
            ->and(dictationProposals($this->companyId))->toHaveCount(2);
    });

    it('proposal_ids jdou v pořadí řádků bloku, i když návrh druhého řádku vznikl dřív', function () {
        $skirting = PriceList::confirmedItem($this->company, 'Lišty', 4000);
        $answered = itemChangeAnswered($this, [['item' => $this->item, 'price' => PreviewBlocks::price(38000)], ['item' => PreviewBlocks::listed($skirting, 'lišty'), 'price' => PreviewBlocks::price(4500)]]);
        $id = (string) $answered->json('id');
        $ids = $answered->json('proposal_ids');
        DB::connection(Connections::OWNER)->table('proposals')->where('idempotency_key', "dictation:{$id}:proposal:r1")->update(['created_at' => DB::raw("created_at + interval '1 hour'")]);

        DictationApi::finish($this, $this->token, $this->companyId, $id)->assertOk()->assertJsonPath('proposal_ids', $ids);
        expect(array_map(fn (string $proposal) => Proposals::load($this->company, $proposal)->idempotency_key, $ids))
            ->toBe(["dictation:{$id}:proposal:r1", "dictation:{$id}:proposal:r2"]);
    });

    it('blok bez změny ceny, s jinou jednotkou nebo s volnou položkou otázku ani návrh nemá a nic nevaruje ani neodmítá', function (Closure $values) {
        Log::spy();
        $finished = ItemDictations::finished($this, $this->token, $this->companyId, [$values($this->item)]);
        $id = (string) $finished->json('id');

        expect($finished->json('proposal_ids'))->toBe([])
            ->and($finished->json('questions'))->toBe([])
            ->and(dictationProposals($this->companyId))->toBe([])
            ->and(CompanyContext::run($this->companyId, fn () => DB::table('action_invocations')->where('idempotency_key', 'like', "dictation:{$id}:%")->count()))->toBe(0);
        Log::shouldNotHaveReceived('warning');
    })->with([
        'stejná cena jako v ceníku' => [fn (array $item) => ['item' => $item, 'price' => PreviewBlocks::price(35000)]],
        'jiná jednotka' => [fn (array $item) => ['item' => $item, 'unit' => ['kind' => 'unit', 'value' => 'piece'], 'price' => PreviewBlocks::price(38000)]],
        'volná položka' => [fn (array $item) => ['item' => ['kind' => 'free_item', 'said_name' => 'lišta'], 'price' => PreviewBlocks::price(4000)]],
    ]);
});

it('druh věty bez příkazu (faktura) návrh nemá', function () {
    FakeModel::swap([DictationReplies::router('invoice', ['kind' => 'new_person', 'said' => 'Novák']), DictationReplies::invoice()]);
    $id = DictationApi::started($this, $this->token, $this->companyId);
    DictationApi::window($this, $this->token, $this->companyId, $id, 1, ['faktura Novákovi'])->assertJsonPath('outcome', 'processed');

    DictationApi::finish($this, $this->token, $this->companyId, $id)->assertOk()->assertJson(['finished' => true, 'proposal_ids' => []]);
    expect(dictationProposals($this->companyId))->toBe([]);
});
