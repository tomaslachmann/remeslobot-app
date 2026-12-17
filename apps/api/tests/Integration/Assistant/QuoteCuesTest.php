<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Context\Dossier\Observations\QuoteChanges\QuoteChanges;
use App\Domain\Assistant\Context\Dossier\OpenItems\Quotes\QuoteItems;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\RevisitAt\RevisitAtTool;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Proposal;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\DeclineQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Units\Unit;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Nabídky v myšlení (#1533, story #47 UC-3, UC-6, UC-8): odeslané nabídky čekající na zákazníka jsou ve složce
 * (`open_quotes`) s datem odeslání, platností a otevřením; odeslání, přijetí, odmítnutí i stažení jsou podněty nad
 * zakázkou a složka v `quote_changes` řekne, co se stalo, kdo to udělal a za kolik. Kdy se ozvat, rozhodne Bára
 * (ADR 0044); lhůtu urgence kód nepočítá (dohoda řemeslníka, #56). Nabídka: 20 m² po 350 Kč, neplátce DPH, tedy
 * 7 000 Kč (700 000 haléřů), platí do 5. 12. 2026; odeslaná 20. 11. 2026 v 10:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník přijal | podnět nad zakázkou z `quote.accepted`; tah Hlídače → složka `quote.accepted` od `customer_link` s částkou z verze → oznámení řemeslníkovi; zákazníkovi nic |
 * | nabídka odeslaná, bez reakce | podnět z `quote.sent`; ve složce zakázky s datem odeslání, platností, `opened: false` |
 * | ráno v poradě | odeslaná nabídka i ve složce firmy |
 * | zákazník nabídku otevřel | `opened: true` s časem otevření |
 * | po platnosti | ve složce zůstává s `lapsed` |
 * | přijatá nabídka | ze složky zmizí |
 * | stažená nabídka | ze složky zmizí, podnět z `quote.withdrawn` |
 * | ztracená zakázka odmítne nabídku | `quote.declined` ve složce od řemeslníka, ne od zákazníka |
 * | zákazník odmítl v portálu s důvodem / bez důvodu (#1542) | `quote.declined` od `customer_link` s `customer_words` / bez klíče |
 * | nabídka jiné firmy | ve složce není |
 * | zákazník otevřel verzi 1, řemeslník poslal verzi 2 (25 m², 8 750 Kč) | ve složce verze 2 s částkou verze 2 a `opened_revision_no: 1`; v `quote_changes` každé odeslání s částkou své verze a druhé od řemeslníka |
 * | tah po odeslání nabídky řemeslníkem | Bára si nastaví návrat (`revisit_at`), nikomu nic nepíše; složka řekne, že odeslal řemeslník |
 * | dvě čekající nabídky | od nejstaršího odeslání |
 * | složka člověka | nabídky jeho otevřených zakázek |
 * | zrušená zakázka bez dokladů | její čekající nabídka není ani ve složce firmy |
 * | zákazník přijal nabídku, která čekala u zrušené zakázky | zakázka se otevře na domluveno (#2050), stráž podnět nezahodí, Bára to řekne řemeslníkovi |
 * | nová nabídka u ztracené zakázky, zákazník ji přijal | zakázka se otevře na nabídnuto, pak domluveno (#2050); nabídka byla ve složce firmy, podnět přijetí projde a Bára to řekne řemeslníkovi |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    test()->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Prague'));
    $this->company = Companies::create('Hájek podlahy');
    Companies::addMember($this->company, Companies::user());
    // Spouštěč podnětů čte od okamžiku, kdy se poprvé spustí (`StartFrom::Now`).
    app(EventConsumers::class)->run();
    $this->quote = quoteCueSent($this->company);
    $this->job = Quotes::load($this->company, $this->quote)->job_id;
});

afterEach(fn () => Turns::repairInserts());

/** Odeslaná nabídka (verze 1) u nové zakázky nového zákazníka; vrátí ID nabídky. */
function quoteCueSent(Company $company, string $phone = '777123456'): string
{
    $id = Quotes::create($company, $phone);
    expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();

    return $id;
}

/** Aktér z platného odkazu zakázky pro jejího zákazníka (jako zákazník v portálu). */
function quoteCueCustomer(Company $company, string $job): Actor
{
    $links = app(PortalLinks::class);
    $token = $links->issue(Rules::tradesman($company), $job, Jobs::load($company, $job)->customer_person_id);

    return CompanyContext::run($company->id, fn () => $links->actor($links->open($token) ?? throw new LogicException('Odkaz neplatí.')));
}

/** Zákazník přes odkaz přijme verzi 1 nabídky. */
function quoteCueAccept(Company $company, string $quote, string $job): void
{
    $revision = Quotes::revision($company, $quote)->id;
    expect(app(Actions::class)->run(quoteCueCustomer($company, $job), new AcceptQuote($quote, $revision, 2))->ok())->toBeTrue();
}

/** Typy událostí, ze kterých vznikly podněty `event` nad zakázkou `$job`; konzumenti běží. */
function quoteCueTypes(Company $company, string $job): array
{
    app(EventConsumers::class)->run();

    return CompanyContext::run($company->id, fn () => AssistantCue::query()->where('subject_type', 'job')->where('subject_id', $job)->where('kind', CueKind::Event)
        ->orderBy('created_at')->get()->map(fn (AssistantCue $cue) => (string) DB::table('domain_events')->where('id', $cue->source_ref)->value('type'))
        ->filter(fn (string $type) => str_starts_with($type, 'quote.'))->values()->all());
}

/** Odeslané nabídky ve složce subjektu. */
function quoteCueItems(Company $company, string $type, string $id, ?CarbonImmutable $at = null): array
{
    return Dossiers::of($company, $type, $id, $at)['open_items'][QuoteItems::NAME] ?? [];
}

/** Tah Hlídače nad zakázkou, ve kterém model udělá `$call` a pak mlčí; vrátí model. */
function quoteCueThought(Company $company, string $job, Reply $call): FakeModel
{
    $model = FakeModel::swap([$call, ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($company->id, 'job', $job, AssistantMode::Watcher);

    return $model;
}

it('zákazník přijal: podnět nad zakázkou, Bára ve složce vidí přijetí s částkou z verze a řekne to řemeslníkovi', function () {
    quoteCueAccept($this->company, $this->quote, $this->job);
    expect(quoteCueTypes($this->company, $this->job))->toBe(['quote.sent', 'quote.accepted']);
    $messages = CompanyActions::count($this->company, 'room_messages');

    $model = quoteCueThought($this->company, $this->job, Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Jan Novák přijal nabídku na 7 000 Kč. Domluvíme termín?'], id: 'call_notice'));

    $notices = CompanyContext::run($this->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'notice')->get()->map(fn (Proposal $notice) => [$notice->subject_type, $notice->subject_id, $notice->payload['text']])->all());
    $cues = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->where('subject_id', $this->job)->pluck('status')->all());
    expect($model->prompts()[0]->system)->toContain('"event":"quote.accepted","by":"customer_link","revision_no":1,"payable":"7 000 Kč"')
        ->and($notices)->toBe([['job', $this->job, 'Jan Novák přijal nabídku na 7 000 Kč. Domluvíme termín?']])
        ->and($cues)->each->toBe(CueStatus::Thought)
        ->and(quoteCueItems($this->company, 'job', $this->job))->toBe([])
        ->and(CompanyActions::count($this->company, 'room_messages'))->toBe($messages);
});

it('nabídka odeslaná bez reakce: podnět z odeslání a ve složce zakázky s datem, platností a bez otevření', function () {
    expect(quoteCueTypes($this->company, $this->job))->toBe(['quote.sent']);

    $items = quoteCueItems($this->company, 'job', $this->job, CarbonImmutable::parse('2026-11-25 08:00', 'Europe/Prague'));

    expect($items)->toBe([[
        'quote_id' => $this->quote,
        'job_id' => $this->job,
        'revision_no' => 1,
        'sent_at' => '2026-11-20T10:00:00+01:00',
        'days_since_sent' => 5,
        'valid_until' => '2026-12-05',
        'payable' => '7 000 Kč',
        'opened' => false,
    ]]);
});

it('ráno v poradě: odeslaná nabídka je i ve složce firmy', function () {
    expect(array_column(quoteCueItems($this->company, 'company', $this->company->id), 'quote_id'))->toBe([$this->quote]);
});

it('zákazník nabídku v portálu otevřel: složka to řekne i s časem otevření', function () {
    $token = app(PortalLinks::class)->issue(Rules::tradesman($this->company), $this->job, Jobs::load($this->company, $this->job)->customer_person_id);
    $this->get("/p/{$token}")->assertOk();

    $item = quoteCueItems($this->company, 'job', $this->job)[0];

    expect($item['opened'])->toBeTrue()
        // Čas otevření je čas zápisu události v databázi, ne čas testu.
        ->and($item['opened_at'])->toBeString()
        ->and($item)->not->toHaveKey('opened_revision_no');
});

it('po platnosti nabídka ve složce zůstává s příznakem lapsed', function () {
    $item = quoteCueItems($this->company, 'job', $this->job, CarbonImmutable::parse('2026-12-06 08:00', 'Europe/Prague'))[0];

    expect($item['lapsed'])->toBeTrue()->and($item['valid_until'])->toBe('2026-12-05');
});

it('stažená nabídka ze složky zmizí a stažení je podnět', function () {
    expect(Quotes::run($this->company, new WithdrawQuote($this->quote, 2))->ok())->toBeTrue();

    expect(quoteCueTypes($this->company, $this->job))->toBe(['quote.sent', 'quote.withdrawn'])
        ->and(quoteCueItems($this->company, 'job', $this->job))->toBe([]);
});

it('ztracená zakázka odmítne nabídku: složka řekne, že to byl řemeslník, ne zákazník', function () {
    $tradesman = Rules::tradesman($this->company);
    expect(Jobs::run($this->company, new AdvanceJobStatus($this->job, JobStatus::Lost, CloseReason::Price), actor: $tradesman)->ok())->toBeTrue();

    $changes = Dossiers::of($this->company, 'job', $this->job)['observations'][QuoteChanges::NAME];

    expect(quoteCueTypes($this->company, $this->job))->toBe(['quote.sent', 'quote.declined'])
        ->and(array_map(fn (array $row) => [$row['event'], $row['by']], $changes))->toBe([['quote.sent', 'system'], ['quote.declined', 'tradesman']])
        ->and(quoteCueItems($this->company, 'job', $this->job))->toBe([]);
});

it('zákazník odmítl v portálu: Bára ve složce vidí odmítnutí od zákazníka a jeho důvod jako slova zákazníka, bez důvodu klíč chybí', function (?string $reason) {
    $revision = Quotes::revision($this->company, $this->quote)->id;
    expect(app(Actions::class)->run(quoteCueCustomer($this->company, $this->job), new DeclineQuote($this->quote, $revision, $reason, 2))->ok())->toBeTrue()
        ->and(quoteCueTypes($this->company, $this->job))->toBe(['quote.sent', 'quote.declined']);

    $model = FakeModel::swap([ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($this->company->id, 'job', $this->job, AssistantMode::Watcher);
    $changes = Dossiers::of($this->company, 'job', $this->job)['observations'][QuoteChanges::NAME];
    $words = $reason === null ? [] : ['customer_words' => $reason];

    expect($model->prompts()[0]->system)->toContain('"event":"quote.declined","by":"customer_link","revision_no":1,"payable":"7 000 Kč"')
        ->and(array_map(fn (array $row) => array_intersect_key($row, ['event' => 1, 'customer_words' => 1]), $changes))
        ->toBe([['event' => 'quote.sent'], ['event' => 'quote.declined', ...$words]])
        ->and(str_contains($model->prompts()[0]->system, '"customer_words":"Je to na nás moc drahé."'))->toBe($reason !== null);
})->with(['s důvodem' => ['Je to na nás moc drahé.'], 'bez důvodu' => [null]]);

it('nabídka jiné firmy ve složce není', function () {
    $other = Companies::create('Dvořák okna');
    $foreign = quoteCueSent($other);

    expect(array_column(quoteCueItems($this->company, 'company', $this->company->id), 'quote_id'))->toBe([$this->quote])
        ->and(array_column(quoteCueItems($other, 'company', $other->id), 'quote_id'))->toBe([$foreign]);
});

/** Zákazník otevře verzi 1 v portálu a řemeslník pak pošle verzi 2 (25 m², 8 750 Kč) o den později. */
function quoteCueSecondRevision(Company $company, string $quote, string $job): void
{
    $token = app(PortalLinks::class)->issue(Rules::tradesman($company), $job, Jobs::load($company, $job)->customer_person_id);
    test()->get("/p/{$token}")->assertOk();
    test()->travelTo(CarbonImmutable::parse('2026-11-21 09:00', 'Europe/Prague'));
    $content = new QuoteContent([new QuoteLine('Pokládka vinylu', '25.000', Unit::SquareMetre, 35000, 'non_payer', null, 'said')], 'net', '2026-11-05', '2026-12-05');
    expect(CompanyActions::run($company, new EditQuote($quote, 2, $content))->ok())->toBeTrue();
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    expect(app(Actions::class)->run(Rules::tradesman($company), SendQuote::direct($quote, 3), null, Quotes::SIGNED)->ok())->toBeTrue();
}

it('zákazník otevřel verzi 1 a odešla verze 2: složka ukáže verzi 2 s její částkou, postřeh každé odeslání s částkou své verze', function () {
    quoteCueSecondRevision($this->company, $this->quote, $this->job);

    $item = quoteCueItems($this->company, 'job', $this->job)[0];
    $changes = Dossiers::of($this->company, 'job', $this->job)['observations'][QuoteChanges::NAME];

    expect([$item['revision_no'], $item['payable'], $item['opened_revision_no'], $item['sent_at']])->toBe([2, '8 750 Kč', 1, '2026-11-21T09:00:00+01:00'])
        ->and(array_map(fn (array $row) => [$row['event'], $row['by'], $row['revision_no'], $row['payable']], $changes))
        ->toBe([['quote.sent', 'system', 1, '7 000 Kč'], ['quote.sent', 'tradesman', 2, '8 750 Kč']]);
});

it('tah po odeslání nabídky řemeslníkem: Bára si nastaví návrat a nikomu nic nenapíše', function () {
    quoteCueSecondRevision($this->company, $this->quote, $this->job);
    quoteCueTypes($this->company, $this->job);
    $messages = CompanyActions::count($this->company, 'room_messages');

    $model = quoteCueThought($this->company, $this->job, Reply::withToolCall(RevisitAtTool::NAME, ['when' => '2026-11-26T09:00:00+01:00', 'reason' => 'waiting_for_customer'], id: 'call_revisit'));

    $decisions = CompanyContext::run($this->company->id, fn () => AssistantDecision::query()->where('subject_id', $this->job)->get()->map(fn (AssistantDecision $decision) => [$decision->kind, $decision->revisit_at?->toIso8601String()])->all());
    $notices = CompanyContext::run($this->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->count());
    expect($model->prompts()[0]->system)->toContain('"event":"quote.sent","by":"tradesman","revision_no":2')
        ->and($decisions)->toBe([[DecisionKind::Revisit, '2026-11-26T08:00:00+00:00']])
        ->and($notices)->toBe(0)
        ->and(CompanyActions::count($this->company, 'room_messages'))->toBe($messages);
});

it('dvě čekající nabídky jsou ve složce firmy od nejstaršího odeslání', function () {
    test()->travelTo(CarbonImmutable::parse('2026-11-21 10:00', 'Europe/Prague'));
    $later = quoteCueSent($this->company, '777999888');

    expect(array_column(quoteCueItems($this->company, 'company', $this->company->id), 'quote_id'))->toBe([$this->quote, $later]);
});

it('složka člověka nese nabídky jeho otevřených zakázek', function () {
    $person = Jobs::load($this->company, $this->job)->customer_person_id;
    // Místnost člověka vznikne první zprávou z jeho čísla.
    Rooms::sms($this->company, '+420777123456');

    expect(array_column(quoteCueItems($this->company, 'room', Dossiers::room($this->company, $person)), 'quote_id'))->toBe([$this->quote]);
});

it('zrušená zakázka bez dokladů: její čekající nabídka není ve složce firmy', function () {
    // Zrušit jde jen domluvenou zakázku (nabídnutou jde jen ztratit a ztráta čekající nabídky odmítne).
    $tradesman = Rules::tradesman($this->company);
    expect(Jobs::run($this->company, new AdvanceJobStatus($this->job, JobStatus::Agreed), actor: $tradesman)->ok())->toBeTrue()
        ->and(Jobs::run($this->company, new AdvanceJobStatus($this->job, JobStatus::Cancelled, CloseReason::CustomerCancelled), actor: $tradesman)->ok())->toBeTrue();

    expect(quoteCueItems($this->company, 'company', $this->company->id))->toBe([]);
});

it('zákazník přijal nabídku, která čekala u zrušené zakázky: zakázka se otevře, podnět projde a Bára to řekne řemeslníkovi', function () {
    $tradesman = Rules::tradesman($this->company);
    expect(Jobs::run($this->company, new AdvanceJobStatus($this->job, JobStatus::Agreed), actor: $tradesman)->ok())->toBeTrue()
        ->and(Jobs::run($this->company, new AdvanceJobStatus($this->job, JobStatus::Cancelled, CloseReason::CustomerCancelled), actor: $tradesman)->ok())->toBeTrue();

    quoteCueAccept($this->company, $this->quote, $this->job);
    expect(Jobs::load($this->company, $this->job)->status)->toBe(JobStatus::Agreed)
        ->and(quoteCueTypes($this->company, $this->job))->toBe(['quote.sent', 'quote.accepted']);

    $model = quoteCueThought($this->company, $this->job, Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Jan Novák přijal nabídku na 7 000 Kč.'], id: 'call_notice'));

    $notices = CompanyContext::run($this->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'notice')->pluck('subject_id')->all());
    $cues = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->where('subject_id', $this->job)->pluck('status')->all());
    expect($model->prompts()[0]->system)->toContain('"event":"quote.accepted","by":"customer_link"')
        ->and($notices)->toBe([$this->job])
        ->and($cues)->not->toContain(CueStatus::Dropped);
});

it('nová nabídka u ztracené zakázky: zakázka se otevře, nabídka je ve složce; přijetí probudí Báru a řemeslník se to dozví', function () {
    expect(Jobs::run($this->company, new AdvanceJobStatus($this->job, JobStatus::Lost, CloseReason::Price), actor: Rules::tradesman($this->company))->ok())->toBeTrue();
    $second = CompanyActions::run($this->company, new CreateQuote($this->job, Quotes::content()))->data['quote_id'];

    expect(Quotes::run($this->company, SendQuote::direct($second, 1))->ok())->toBeTrue()
        ->and(Jobs::load($this->company, $this->job)->status)->toBe(JobStatus::Quoted)
        ->and(array_column(quoteCueItems($this->company, 'company', $this->company->id), 'quote_id'))->toBe([$second]);

    quoteCueAccept($this->company, $second, $this->job);
    expect(Jobs::load($this->company, $this->job)->status)->toBe(JobStatus::Agreed)
        ->and(quoteCueTypes($this->company, $this->job))->toBe(['quote.sent', 'quote.declined', 'quote.sent', 'quote.accepted']);

    $model = quoteCueThought($this->company, $this->job, Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Jan Novák přijal novou nabídku na 7 000 Kč.'], id: 'call_notice'));

    $notices = CompanyContext::run($this->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'notice')->pluck('subject_id')->all());
    $cues = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->where('subject_id', $this->job)->pluck('status')->all());
    expect($model->prompts()[0]->system)->toContain('"event":"quote.accepted","by":"customer_link"')
        ->and($notices)->toBe([$this->job])
        ->and($cues)->not->toContain(CueStatus::Dropped);
});
