<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\EditPaper;
use App\Domain\Papers\Content\Blocks\PaperBlockTypes;
use App\Domain\Papers\Content\PaperContent;
use App\Domain\Papers\Papers;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Obsah dokumentu (#2285): druhy bloků, meze a příslušnost fotek, zkoušené přes založení a úpravu dokumentu.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    $this->company = Companies::create('Hájek');
    $this->customer = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->job = Jobs::create($this->company, $this->customer);
    $this->tradesman = Actor::tradesman($this->company->id, (string) Str::uuid7());
    $this->create = fn (array $blocks, string $title = 'Smlouva', array $signers = [], ?string $personId = null): Result => CompanyActions::run(
        $this->company, new CreatePaper($personId === null ? $this->job : null, $personId, $title, $blocks, $signers), actor: $this->tradesman,
    );
    $this->content = fn (string $id): array => CompanyContext::run($this->company->id, fn () => Papers::find($id)->latestVersion()->content);
    $this->photo = fn (Company $company, string $subject, string $suffix, string $type = 'job'): string => app(Files::class)
        ->storeTrusted(Actor::system($company->id), FileFixtures::stream(FileFixtures::png($suffix)), $type, $subject, 'communication');
});

it('uloží všechny druhy bloků v pořadí a se stejným obsahem', function () {
    $blocks = [
        ['type' => 'heading', 'slots' => ['text' => 'Předmět smlouvy', 'level' => 2]],
        ['type' => 'paragraph', 'slots' => ['text' => "Zhotovitel provede obklad.\nCena je 45 000 Kč."]],
        ['type' => 'list', 'slots' => ['items' => ['obklad', 'spáry'], 'ordered' => true]],
        ['type' => 'table', 'slots' => ['columns' => ['', 'Množství'], 'rows' => [['Obklad', '12 m²'], ['Spára', '']]]],
        ['type' => 'photos', 'slots' => ['file_ids' => [($this->photo)($this->company, $this->job, 'a'), ($this->photo)($this->company, $this->company->id, 'b', 'company')]]],
    ];

    $result = ($this->create)($blocks);

    expect($result->ok())->toBeTrue()
        ->and(array_map(fn (array $block) => ['type' => $block['type'], 'slots' => $block['slots']], ($this->content)($result->data['paper_id'])))->toEqual($blocks);
});

it('neplatný blok odmítne s pořadím a nic nezapíše', function (mixed $block) {
    $result = ($this->create)([['type' => 'paragraph', 'slots' => ['text' => 'Úvod.']], $block]);

    expect($result->data)->toMatchArray(['code' => PaperBlockTypes::INVALID, 'position' => 2])
        ->and(CompanyActions::count($this->company, 'papers'))->toBe(0);
})->with([
    'neznámý druh' => [['type' => 'video', 'slots' => ['text' => 'x']]],
    'bez slotů' => [['type' => 'paragraph']],
    'klíč navíc v bloku' => [['type' => 'paragraph', 'slots' => ['text' => 'x'], 'color' => 'red']],
    'není blok' => ['text'],
    'slot navíc' => [['type' => 'paragraph', 'slots' => ['text' => 'x', 'color' => 'red']]],
    'prázdné sloty' => [['type' => 'paragraph', 'slots' => []]],
    'prázdný text' => [['type' => 'paragraph', 'slots' => ['text' => '  ']]],
    'dlouhý odstavec' => [['type' => 'paragraph', 'slots' => ['text' => str_repeat('a', 10_001)]]],
    'úroveň nadpisu' => [['type' => 'heading', 'slots' => ['text' => 'x', 'level' => 4]]],
    'prázdný seznam' => [['type' => 'list', 'slots' => ['items' => [], 'ordered' => false]]],
    'řádek tabulky s jiným počtem buněk' => [['type' => 'table', 'slots' => ['columns' => ['A', 'B'], 'rows' => [['1', '2'], ['1']]]]],
    'fotka bez ID souboru' => [['type' => 'photos', 'slots' => ['file_ids' => ['fotka.jpg']]]],
]);

it('dokument mimo meze odmítne', function (Closure $input, string $code) {
    $result = ($this->create)(...$input());

    expect($result->data['code'] ?? null)->toBe($code)->and(CompanyActions::count($this->company, 'papers'))->toBe(0);
})->with(function () {
    $text = fn (string $text): array => ['type' => 'paragraph', 'slots' => ['text' => $text]];

    return [
        'prázdný název' => [fn () => [[$text('x')], '  ', []], 'invalid_paper_title'],
        'dlouhý název' => [fn () => [[$text('x')], str_repeat('a', PaperContent::MAX_TITLE + 1), []], 'invalid_paper_title'],
        'bez bloků' => [fn () => [[], 'Smlouva', []], 'invalid_paper_length'],
        'moc bloků' => [fn () => [array_fill(0, PaperContent::MAX_BLOCKS + 1, $text('x')), 'Smlouva', []], 'invalid_paper_length'],
        'moc dlouhý celkem' => [fn () => [array_fill(0, 21, $text(str_repeat('a', 10_000))), 'Smlouva', []], 'invalid_paper_length'],
        'neznámý podepisující' => [fn () => [[$text('x')], 'Smlouva', ['witness']], 'invalid_paper_signers'],
        'neznámé ID bloku' => [fn () => [[['id' => (string) Str::uuid7(), ...$text('x')]], 'Smlouva', []], 'unknown_paper_block'],
        'neexistující fotka' => [fn () => [[['type' => 'photos', 'slots' => ['file_ids' => [(string) Str::uuid7()]]]], 'Smlouva', []], 'photo_not_found'],
        'moc fotek ve víc blocích' => [fn () => [array_map(
            fn (): array => ['type' => 'photos', 'slots' => ['file_ids' => array_map(fn () => (string) Str::uuid7(), range(1, 16))]], [1, 2],
        ), 'Smlouva', []], 'too_many_photos'],
    ];
});

it('jeden blok nejde poslat dvakrát pod stejným ID', function () {
    $id = ($this->create)([['type' => 'paragraph', 'slots' => ['text' => 'x']]])->data['paper_id'];
    [$block] = ($this->content)($id);

    $result = CompanyActions::run($this->company, new EditPaper($id, 1, blocks: [$block, $block]), actor: $this->tradesman);

    expect($result->data['code'] ?? null)->toBe('duplicate_paper_block');
});

it('fotku jiné zakázky a jiné firmy odmítne, i u dokumentu na člověka', function () {
    $otherJob = Jobs::create($this->company, People::create($this->company, 'Petr Dvořák', '+420602555333'));
    $otherCompany = Companies::create('Novák');
    $photos = fn (string $id): array => [['type' => 'photos', 'slots' => ['file_ids' => [$id]]]];
    $ofOtherJob = ($this->photo)($this->company, $otherJob, 'jiná');
    $ofOtherCompany = ($this->photo)($otherCompany, Jobs::create($otherCompany, People::create($otherCompany, 'Eva', '+420602555222')), 'cizí');

    expect(($this->create)($photos($ofOtherJob))->data)->toMatchArray(['code' => PaperContent::PHOTO_OF_OTHER_JOB, 'photo_file_ids' => [$ofOtherJob]])
        ->and(($this->create)($photos($ofOtherJob), personId: $this->customer)->data['code'] ?? null)->toBe(PaperContent::PHOTO_OF_OTHER_CUSTOMER)
        ->and(($this->create)($photos($ofOtherCompany))->data['code'] ?? null)->toBe('photo_not_found')
        ->and(CompanyActions::count($this->company, 'papers'))->toBe(0);
});

it('fotku jiného zákazníka bez zakázky odmítne u zakázky i u člověka, fotku ze zprávy téhož zákazníka pustí', function (string $source) {
    $photos = fn (string $id): array => [['type' => 'photos', 'slots' => ['file_ids' => [$id]]]];
    $of = fn (string $personId, string $phone): string => $source === 'person'
        ? ($this->photo)($this->company, $personId, $phone, 'person')
        : ($this->photo)($this->company, CompanyActions::string(Rooms::sms($this->company, $phone)->messageId, 'Zpráva nevznikla.'), $phone, 'message');
    $foreign = $of(People::create($this->company, 'Petr Dvořák', '+420602555333'), '+420602555333');
    $own = $of($this->customer, '+420602555111');

    foreach ([null, $this->customer] as $personId) {
        expect(($this->create)($photos($foreign), personId: $personId)->data)
            ->toMatchArray(['code' => PaperContent::PHOTO_OF_OTHER_CUSTOMER, 'photo_file_ids' => [$foreign]])
            ->and(($this->create)($photos($own), personId: $personId)->ok())->toBeTrue();
    }
})->with(['soubor člověka' => ['person'], 'zpráva mimo zakázku' => ['message']]);

it('dokument na člověka smí fotku z kterékoli jeho zakázky, dokument zakázky z jiné jeho zakázky ne', function () {
    $second = ($this->photo)($this->company, Jobs::create($this->company, $this->customer), 'druhá');
    $blocks = fn (string ...$ids): array => [['type' => 'photos', 'slots' => ['file_ids' => $ids]]];

    expect(($this->create)($blocks(($this->photo)($this->company, $this->job, 'první'), $second), personId: $this->customer)->ok())->toBeTrue()
        ->and(($this->create)($blocks($second))->data['code'] ?? null)->toBe(PaperContent::PHOTO_OF_OTHER_JOB);
});

it('ID fotek uloží malými písmeny a bez opakování', function () {
    $photo = ($this->photo)($this->company, $this->job, 'a');

    $id = ($this->create)([['type' => 'photos', 'slots' => ['file_ids' => [strtoupper($photo), $photo]]]])->data['paper_id'];

    expect(($this->content)($id)[0]['slots'])->toBe(['file_ids' => [strtolower($photo)]]);
});
