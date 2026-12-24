<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\DraftPaper\DraftPaperTool;
use App\Domain\Assistant\Tools\DraftPaper\DroppedBlocks;
use App\Domain\Assistant\Tools\DraftPaper\PaperFileOrder;
use App\Domain\Assistant\Tools\DraftPaper\PaperPdfRetry;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\Blocks\Paper\PaperBlock;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Actions\DiscardPaper;
use App\Domain\Papers\Paper;
use App\Domain\Papers\PaperVersion;
use App\Domain\Papers\Pdf\RenderPaperPdf;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Dokument z věty řemeslníka `draft_paper` (#2286, story #2282). Model je falešný, tabulka chování z ticketu:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Napiš Novákovi záruční list“ | dokument s verzí 1 u něj, výsledek ukáže bloky s ID; nic neodešlo, žádná karta |
 * | totéž u zakázky | dokument patří zakázce |
 * | „Přepiš druhý odstavec“ | nová verze, blok poslaný jen jako ID zůstane doslova; stará verze beze změny |
 * | úprava bez některého bloku | blok zmizí a výsledek ho i s obsahem vyjmenuje, i v obnoveném tahu |
 * | blok jen s ID, které dokument nemá | odmítnuto s důvodem o ID |
 * | „Udělej smlouvu jako u Nováka“ | Bára si dřívější dokument přečte přes `get_record` a napíše nový |
 * | chybí obsah, není jasné komu, víc Nováků | nic nevznikne, Bára se zeptá |
 * | po doptání `person_id` jednoho z nich | dokument vznikne jen u něj |
 * | fotka jiného zákazníka | odmítnuto s ID fotky |
 * | neznámý, zahozený a cizí dokument, zakázka cizí firmy | odmítnuto, nic se nezmění |
 * | PDF verze se nepovedlo a řemeslník ho chce znovu | jeden nový pokus a jedno oznámení na tah, i když Bára volá dvakrát; nic ji nevybízí poslat změny |
 * | „pošli mi to ve Wordu“ (#2287), i spolu se založením | jeden Word poslední verze, dokument beze změny; bez řeči o Wordu žádný |
 * | obnovený tah / souběžná změna | nic znovu, totéž / CONFLICT |
 */

uses(CleanDatabase::class);

const PAPER_CALL = ['paper_id' => null, 'job_id' => null, 'name' => null, 'person_id' => null, 'title' => null, 'blocks' => null, 'signers' => null, 'format' => null];

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->novak = People::create($this->scene->company, 'Jan Novák', '+420602555111');
    $this->job = Jobs::create($this->scene->company, $this->novak, 'Koupelna Novák');
    BlindFake::knows($this->job, 'zakázka z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
    $this->blocks = [
        ['type' => 'heading', 'slots' => ['text' => 'Záruka', 'level' => 1]],
        ['type' => 'paragraph', 'slots' => ['text' => 'Na obklad je záruka 24 měsíců.']],
    ];
    $this->in = fn (Closure $read): mixed => CompanyContext::run($this->scene->company->id, $read);
    /** Verze všech dokumentů firmy: [název, texty bloků]. */
    $this->versions = fn (): array => ($this->in)(fn () => PaperVersion::query()->orderBy('created_at')->orderBy('number')->get()
        ->map(fn (PaperVersion $version) => [$version->title, array_map(fn (array $block) => $block['slots']['text'] ?? null, $version->content)])->all());
    /** Dokument založený přímo akcí na zakázku Nováka. */
    $this->existing = function (string $title = 'Záruční list'): Paper {
        $id = CompanyActions::run($this->scene->company, new CreatePaper($this->job, null, $title, $this->blocks), actor: $this->scene->tradesman())->data['paper_id'];
        BlindFake::knows($id, 'dokument z přípravy testu; Bára ho má z hledání, test ten krok vynechává');

        return ($this->in)(fn () => Paper::query()->findOrFail($id));
    };
    $this->blockIds = fn (Paper $paper): array => ($this->in)(function () use ($paper): array {
        $ids = array_column($paper->latestVersion()->content, 'id');
        array_map(fn (string $id) => BlindFake::knows($id, 'blok dokumentu z přípravy testu; Bára ho má z get_record'), $ids);

        return $ids;
    });
});

afterEach(fn () => Turns::repairInserts());

/** Věta řemeslníka, na kterou Bára zavolá `draft_paper` postupně se vstupy `$inputs`. */
function paperTurn(Appointments $scene, string $said, array ...$inputs): FakeModel
{
    $calls = array_map(fn (array $input, int $i) => Reply::withToolCall(DraftPaperTool::NAME, [...PAPER_CALL, ...$input], id: "call_paper_{$i}"), $inputs, array_keys($inputs));

    return TradesmanTurns::ask($scene, $said, [...$calls, Reply::withText('Hotovo.')]);
}

/** Tělo výsledku se zdrojem na začátku textu (`{source, body}`). */
function paperBody(string $text): array
{
    return json_decode(Str::before($text, "\n\n"), true, flags: JSON_THROW_ON_ERROR)['body'];
}

it('„napiš Novákovi záruční list“: dokument vznikne u něj, výsledek ukáže bloky s ID a nic neodejde', function () {
    [[$text, $error]] = ReplyTurns::results(paperTurn($this->scene, 'Napiš Novákovi záruční list na 24 měsíců.', ['name' => 'Jan Novák', 'title' => 'Záruční list', 'blocks' => $this->blocks]));

    $paper = ($this->in)(fn () => Paper::query()->sole());
    $body = paperBody($text);
    expect($error)->toBeFalse()
        ->and($text)->toEndWith(DraftPaperTool::DRAFTED)
        ->and($paper->only(['job_id', 'person_id', 'title']))->toBe(['job_id' => null, 'person_id' => $this->novak, 'title' => 'Záruční list'])
        ->and($body)->toMatchArray(['address' => "papers/{$paper->id}", 'title' => 'Záruční list', 'state' => Paper::DRAFT, 'customer' => "people/{$this->novak}", 'customer_name' => 'Jan Novák', 'job' => null, 'signers' => []])
        ->and(array_column(array_column($body['blocks'], 'slots'), 'text'))->toBe(['Záruka', 'Na obklad je záruka 24 měsíců.'])
        ->and(array_filter(array_column($body['blocks'], 'id'), Str::isUuid(...)))->toHaveCount(2)
        ->and(TradesmanTurns::outbound($this->scene->company))->toBe(0)
        ->and(CompanyActions::count($this->scene->company, 'proposals'))->toBe(0)
        // Pod kartou v rozhovoru si řemeslník otevře PDF.
        ->and(TradesmanTurns::lastBlock($this->scene))->toEqual(['type' => PaperBlock::NAME, 'slots' => ['paper_id' => $paper->id, 'title' => 'Záruční list']]);
});

it('dokument k zakázce patří zakázce a nese, kdo ho má podepsat', function () {
    [[$text]] = ReplyTurns::results(paperTurn($this->scene, 'Napiš smlouvu na koupelnu.', ['job_id' => "jobs/{$this->job}", 'title' => 'Smlouva o dílo', 'blocks' => $this->blocks, 'signers' => ['customer', 'company']]));

    expect(paperBody($text))->toMatchArray(['job' => "jobs/{$this->job}", 'job_title' => 'Koupelna Novák', 'customer' => "people/{$this->novak}", 'signers' => ['company', 'customer']])
        ->and(($this->in)(fn () => Paper::query()->sole())->only(['job_id', 'person_id']))->toBe(['job_id' => $this->job, 'person_id' => null]);
});

it('„přepiš druhý odstavec“: nová verze, blok poslaný jen jako ID zůstane doslova a stará verze se nezmění', function () {
    $paper = ($this->existing)();
    [$heading, $paragraph] = ($this->blockIds)($paper);

    [[$text, $error]] = ReplyTurns::results(paperTurn($this->scene, 'Přepiš odstavec o záruce na 36 měsíců a přidej poděkování.', ['paper_id' => "papers/{$paper->id}", 'blocks' => [
        ['id' => $heading, 'type' => null, 'slots' => null],
        ['id' => $paragraph, 'type' => 'paragraph', 'slots' => ['text' => 'Na obklad je záruka 36 měsíců.']],
        ['type' => 'paragraph', 'slots' => ['text' => 'Děkujeme.']],
    ]]));

    $blocks = paperBody($text)['blocks'];
    expect($error)->toBeFalse()
        ->and($text)->toEndWith(DraftPaperTool::EDITED)
        ->and(paperBody($text)['version'])->toBe(2)
        ->and(array_slice(array_column($blocks, 'id'), 0, 2))->toBe([$heading, $paragraph])
        ->and($blocks[0]['slots'])->toEqual(['text' => 'Záruka', 'level' => 1])
        ->and(($this->versions)())->toBe([
            ['Záruční list', ['Záruka', 'Na obklad je záruka 24 měsíců.']],
            ['Záruční list', ['Záruka', 'Na obklad je záruka 36 měsíců.', 'Děkujeme.']],
        ]);
});

it('blok, který Bára v úpravě nepošle, zmizí a výsledek ho vyjmenuje i s obsahem', function () {
    $paper = ($this->existing)();
    [, $paragraph] = ($this->blockIds)($paper);

    [[$text, $error]] = ReplyTurns::results(paperTurn($this->scene, 'Přepiš odstavec o záruce na 36 měsíců.', ['paper_id' => $paper->id, 'blocks' => [
        ['id' => $paragraph, 'type' => 'paragraph', 'slots' => ['text' => 'Na obklad je záruka 36 měsíců.']],
    ]]));

    expect($error)->toBeFalse()
        ->and($text)->toEndWith(DraftPaperTool::EDITED.sprintf(DroppedBlocks::SAID, '{"slots":{"level":1,"text":"Záruka"},"type":"heading"}'))
        ->and(array_column(paperBody($text)['blocks'], 'id'))->toBe([$paragraph]);
});

it('blok jen s ID, které dokument nemá, dostane důvod o ID a nic se nezmění', function () {
    $paper = ($this->existing)();
    $unknown = (string) Str::uuid();
    BlindFake::knows($unknown, 'test chyby: ID bloku, které dokument nemá; akce ho má odmítnout');

    [[$text, $error]] = ReplyTurns::results(paperTurn($this->scene, 'Uprav ho.', ['paper_id' => $paper->id, 'blocks' => [['id' => $unknown]]]));

    expect([$text, $error])->toBe([sprintf(DraftPaperTool::NOT_EDITED, 'Blok 1 má ID, které předchozí verze dokumentu nezná. Nový blok pošli bez ID.'), true])
        ->and(($this->versions)())->toHaveCount(1);
});

it('bez změny ukáže, jak dokument vypadá, a stejný obsah novou verzi nezaloží', function () {
    $paper = ($this->existing)();
    $kept = array_map(fn (string $id) => ['id' => $id], ($this->blockIds)($paper));

    [[$shown, $shownError], [$same, $sameError]] = ReplyTurns::results(paperTurn($this->scene, 'Co je v tom záručním listu?', ['paper_id' => $paper->id], ['paper_id' => $paper->id, 'blocks' => $kept]));

    expect([$shownError, $sameError])->toBe([false, false])
        ->and($shown)->toEndWith(DraftPaperTool::NOTHING)
        ->and(paperBody($shown)['title'])->toBe('Záruční list')
        ->and($same)->toEndWith(DraftPaperTool::UNCHANGED)
        ->and(($this->versions)())->toHaveCount(1);
});

it('volání jen s paper_id hotový dokument ukáže i s kartou, pod kterou jde otevřít PDF', function () {
    $paper = ($this->existing)();

    paperTurn($this->scene, 'Ukaž mi ten záruční list.', ['paper_id' => $paper->id]);

    expect(TradesmanTurns::lastBlock($this->scene))->toEqual(['type' => PaperBlock::NAME, 'slots' => ['paper_id' => $paper->id, 'title' => 'Záruční list']])
        ->and(($this->versions)())->toHaveCount(1);
});

it('nepovedené PDF: dvě volání v jednom tahu pošlou jeden nový pokus, nová žádost řemeslníka další', function () {
    Queue::fake([RenderPaperPdf::class]);
    $paper = ($this->existing)();
    (new RenderPaperPdf($this->scene->company->id, $paper->id, 1))->failed(null);
    $retries = fn (): array => Queue::pushed(RenderPaperPdf::class, fn (RenderPaperPdf $job) => $job->request !== null)->values()->all();
    $notices = fn (): int => ($this->in)(fn () => DB::table('proposals')->where('type', 'notice')->count());

    $results = ReplyTurns::results(paperTurn($this->scene, 'Zkus to PDF znovu.', ['paper_id' => $paper->id], ['paper_id' => $paper->id]));

    expect($retries())->toHaveCount(1)->and($notices())->toBe(1);
    foreach ($results as [$text]) {
        expect($text)->toEndWith(DraftPaperTool::UNCHANGED.PaperPdfRetry::SAID);
    }
    $retries()[0]->failed(null);
    $retries()[0]->failed(null);
    expect($notices())->toBe(2);

    paperTurn($this->scene, 'Zkus to ještě jednou.', ['paper_id' => $paper->id]);

    expect($retries())->toHaveCount(2);
});

it('„pošli mi to ve Wordu“: Word hotového dokumentu se připraví jednou, dokument se nezmění a Bára ví, kde si ho řemeslník stáhne', function () {
    Queue::fake([RenderPaperPdf::class]);
    $paper = ($this->existing)();
    $words = fn (): array => array_map(fn (RenderPaperPdf $job) => [$job->paperId, $job->number], Queue::pushed(RenderPaperPdf::class, fn (RenderPaperPdf $job) => $job->format === 'docx')->values()->all());

    paperTurn($this->scene, 'Ukaž mi ten záruční list.', ['paper_id' => $paper->id]);
    expect($words())->toBe([]);

    $results = ReplyTurns::results(paperTurn($this->scene, 'Pošli mi ten záruční list ve Wordu.', ['paper_id' => $paper->id, 'format' => 'docx'], ['paper_id' => $paper->id, 'format' => 'docx']));

    foreach ($results as [$text, $error]) {
        expect($error)->toBeFalse()->and($text)->toEndWith(DraftPaperTool::UNCHANGED.sprintf(PaperFileOrder::SAID, 'docx'));
    }
    expect($words())->toBe([[$paper->id, 1]])
        ->and(($this->versions)())->toHaveCount(1)
        ->and(TradesmanTurns::lastBlock($this->scene))->toEqual(['type' => PaperBlock::NAME, 'slots' => ['paper_id' => $paper->id, 'title' => 'Záruční list']]);

    [[$text]] = ReplyTurns::results(paperTurn($this->scene, 'Přejmenuj ho na Záruku a dej mi ho ve Wordu.', ['paper_id' => $paper->id, 'title' => 'Záruka', 'format' => 'docx']));
    expect($text)->toEndWith(DraftPaperTool::EDITED.sprintf(PaperFileOrder::SAID, 'docx'))
        ->and($words())->toBe([[$paper->id, 1], [$paper->id, 2]]);
});

it('„udělej to jako u Nováka“: Bára si dřívější dokument přečte a napíše nový jinému zákazníkovi', function () {
    $paper = ($this->existing)();
    $dvorak = People::create($this->scene->company, 'Petr Dvořák', '+420602555222');

    $model = TradesmanTurns::ask($this->scene, 'Napiš Dvořákovi záruční list jako u Nováka.', [
        Reply::withToolCall(GetRecordTool::NAME, ['address' => "papers/{$paper->id}"], id: 'call_read'),
        function (Prompt $prompt): Reply {
            $read = paperBody(ReplyTurns::lastResult($prompt))['record'];

            return Reply::withToolCall(DraftPaperTool::NAME, [...PAPER_CALL, 'name' => 'Petr Dvořák', 'title' => $read['title'], 'blocks' => array_map(fn (array $block) => ['type' => $block['type'], 'slots' => $block['slots']], $read['blocks'])], id: 'call_write');
        },
        Reply::withText('Hotovo.'),
    ]);

    [, [$text, $error]] = ReplyTurns::results($model);
    expect($error)->toBeFalse()
        ->and(paperBody($text))->toMatchArray(['customer' => "people/{$dvorak}", 'version' => 1])
        ->and(($this->versions)())->toBe(array_fill(0, 2, ['Záruční list', ['Záruka', 'Na obklad je záruka 24 měsíců.']]));
});

it('bez obsahu, bez zákazníka nebo s víc Nováky nic nevznikne a Bára ví, na co se zeptat', function () {
    People::create($this->scene->company, 'Jan Novák', '+420602555333');

    [[$noContent, $contentError], [$noOwner, $ownerError], [$candidates]] = ReplyTurns::results(paperTurn($this->scene, 'Napiš záruční list.',
        ['job_id' => $this->job, 'title' => 'Záruční list'],
        ['title' => 'Záruční list', 'blocks' => $this->blocks],
        ['name' => 'Jan Novák', 'title' => 'Záruční list', 'blocks' => $this->blocks],
    ));

    expect([$noContent, $contentError])->toBe([DraftPaperTool::NO_CONTENT, true])
        ->and([$noOwner, $ownerError])->toBe([DraftPaperTool::NO_OWNER, true])
        ->and($candidates)->toEndWith(DraftPaperTool::AFTER_CANDIDATES)
        ->and(paperBody($candidates)['candidates'])->toHaveCount(2)
        ->and(($this->versions)())->toBe([]);
});

it('po doptání mezi dvěma Nováky pošle Bára person_id a dokument vznikne jen u toho, kterého řemeslník myslí', function () {
    People::create($this->scene->company, 'Jan Novák', '+420602555333');
    $warranty = ['title' => 'Záruční list', 'blocks' => $this->blocks];

    [[$candidates], [$text, $error]] = ReplyTurns::results(paperTurn($this->scene, 'Napiš záruční list Novákovi, tomu s číslem 602 555 111.',
        ['name' => 'Jan Novák', ...$warranty],
        ['person_id' => "people/{$this->novak}", ...$warranty],
    ));

    expect(paperBody($candidates)['candidates'])->toHaveCount(2)
        ->and($error)->toBeFalse()
        ->and($text)->toEndWith(DraftPaperTool::DRAFTED)
        ->and(($this->in)(fn () => Paper::query()->sole())->only(['job_id', 'person_id']))->toBe(['job_id' => null, 'person_id' => $this->novak]);
});

it('fotka jiného zákazníka se odmítne i s jejím ID, ať ji Bára může vynechat', function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    $photo = app(Files::class)->storeTrusted(Actor::system($this->scene->company->id), FileFixtures::stream(FileFixtures::png('cizí')), 'job', $this->scene->jobId, 'communication');
    BlindFake::knows($photo, 'fotka z přípravy testu; Bára ji má jako file_id z rozhovoru');

    [[$text, $error]] = ReplyTurns::results(paperTurn($this->scene, 'Dej tam fotku.', ['name' => 'Jan Novák', 'title' => 'Záruční list', 'blocks' => [['type' => 'photos', 'slots' => ['file_ids' => [$photo]]]]]));

    expect([$text, $error])->toBe([sprintf(DraftPaperTool::NOT_DRAFTED, 'Některé fotky patří jinému zákazníkovi.').sprintf(DraftPaperTool::PHOTOS, $photo), true])
        ->and(($this->versions)())->toBe([]);
});

it('neznámý, zahozený a cizí dokument ani zakázku cizí firmy nástroj nenajde', function () {
    $discarded = ($this->existing)();
    CompanyActions::run($this->scene->company, new DiscardPaper($discarded->id, 1), actor: $this->scene->tradesman());
    $other = Companies::create('Svoboda');
    $foreignJob = Jobs::create($other, People::create($other, 'Petr Dvořák', '777000222'));
    $foreign = CompanyActions::run($other, new CreatePaper($foreignJob, null, 'Smlouva', $this->blocks))->data['paper_id'];
    $unknown = (string) Str::uuid();
    foreach ([$foreignJob, $foreign, $unknown] as $id) {
        BlindFake::knows($id, 'test chyby: id jiné firmy nebo neexistující; nástroj ho má odmítnout');
    }

    $results = ReplyTurns::results(paperTurn($this->scene, 'Přejmenuj ho.', ...[
        ...array_map(fn (string $id) => ['paper_id' => $id, 'title' => 'Jinak'], [$discarded->id, $foreign, $unknown]),
        ['job_id' => $foreignJob, 'title' => 'Smlouva', 'blocks' => $this->blocks],
    ]));

    expect($results)->toBe([...array_fill(0, 3, [DraftPaperTool::NO_PAPER, true]), [DraftPaperTool::NO_OWNER, true]])
        ->and(($this->versions)())->toHaveCount(1)
        ->and(CompanyContext::run($other->id, fn () => Paper::query()->sole()->title))->toBe('Smlouva');
});

it('obnovený tah nic nezapíše znovu a řekne totéž u založení i úpravy', function () {
    $scene = $this->scene;
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $call = function (int $index, array $input) use ($turn, $scene): ToolOutcome {
        $run = new ToolRun($turn, TurnKey::call($turn->id, 1, $index), Actor::assistantFor($scene->company->id, $scene->workerId));
        $outcome = app(DraftPaperTool::class)->run(new ToolCall("call_restored_{$index}", DraftPaperTool::NAME, (string) json_encode([...PAPER_CALL, ...$input])), $run);
        Turns::drainEvents();

        return $outcome;
    };

    $drafted = $call(0, ['job_id' => $this->job, 'title' => 'Záruční list', 'blocks' => $this->blocks]);
    $draftedAgain = $call(0, ['job_id' => $this->job, 'title' => 'Záruční list', 'blocks' => $this->blocks]);
    $rename = ['paper_id' => paperBody($drafted->text)['address'], 'title' => 'Záruka', 'blocks' => [['id' => paperBody($drafted->text)['blocks'][0]['id']]]];
    $edited = $call(1, $rename);
    $editedAgain = $call(1, $rename);

    expect([$draftedAgain->text, $draftedAgain->isError])->toBe([$drafted->text, false])
        ->and($edited->text)->toContain(DraftPaperTool::EDITED, 'Na obklad je záruka 24 měsíců.')
        ->and([$editedAgain->text, $editedAgain->isError])->toBe([$edited->text, false])
        ->and(array_column(($this->versions)(), 0))->toBe(['Záruční list', 'Záruka']);
});

it('dokument změněný někým jiným mezi čtením a zápisem se nepřepíše; Bára dostane CONFLICT', function () {
    $paper = ($this->existing)();
    // Někdo jiný dokument změní hned po tom, co ho nástroj přečetl pro úpravu (jiné spojení, mimo transakci tahu).
    $armed = true;
    Paper::retrieved(function (Paper $read) use (&$armed) {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        if ($armed && array_filter($frames, fn (array $frame) => ($frame['class'] ?? null) === DraftPaperTool::class && $frame['function'] === 'edit') !== []) {
            DB::connection(Connections::OWNER)->table('papers')->where('id', $read->id)->increment('version');
            $armed = false;
        }
    });

    $model = paperTurn($this->scene, 'Přejmenuj ho na Záruku.', ['paper_id' => $paper->id, 'title' => 'Záruka']);

    expect($armed)->toBeFalse()
        ->and(ReplyTurns::results($model))->toBe([[DraftPaperTool::CONFLICT, true]])
        ->and(array_column(($this->versions)(), 0))->toBe(['Záruční list']);
});
