<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Customer\ToolMemory\CustomerToolMemory;
use App\Domain\Assistant\Tools\AgreedTime\Cancel\CancelAgreedTimeTool;
use App\Domain\Assistant\Tools\AgreedTime\Change\ChangeAppointmentTimeTool;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\EnquiryBrief\Customer\UpdateEnquiryBriefTool;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Assistant\Tools\ListJobs\ListJobsTool;
use App\Domain\Assistant\Tools\QuoteAcceptanceLink\SendQuoteAcceptanceLinkTool;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\WithdrawHeldTime\WithdrawHeldTimeTool;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Nástroj `list_jobs` přes šev tahu (#137): Bára dohledá i uzavřené zakázky zákazníka místnosti.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | bez argumentů | otevřené i uzavřené od nejnovější, i zakázka založená v tomto tahu |
 * | `status` open / closed | jen otevřené / jen uzavřené |
 * | `query` | shoda v názvu nebo adrese bez ohledu na háčky a velikost, od nejnovější; adresu výsledek neukáže |
 * | `query` nic nenajde | věta, kde se hledalo, a kolik zakázek je bez `query` |
 * | 50 zakázek | po stránkách, každá právě jednou |
 * | cizí zákazník, zakázka ke kontrole (#738), založená omylem | nikdy, s žádným filtrem |
 * | kurzor jiného zákazníka, jiného filtru, zkomolený | chyba, nic se nenačte |
 * | hovor | datum s rokem, stránka se vejde do stropu výsledku |
 * | uzavřená zakázka v zápisovém nástroji | odmítnutí, nic nevznikne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    // Zákazník `$phone` napíše a model zavolá `list_jobs` se vstupem `$input` (closure se vyhodnotí až v tahu).
    $this->list = function (array|Closure $input = [], string $phone = '777123456', AssistantMode $mode = AssistantMode::Customer): ToolOutcome {
        $room = (string) Rooms::sms($this->scene->company, $phone, 'Jak to vypadá?')->roomId;
        $call = fn (): Reply => Reply::withToolCall(ListJobsTool::NAME, $input instanceof Closure ? $input() : $input, id: 'call_jobs');
        FakeModel::swap([$call, Reply::withText('Podívám se.'), ReplyTurns::forcedFails()]);
        Turns::run($this->scene->company, $room, $mode);

        return RecordingDecision::output('call_jobs');
    };
    // Zakázka zákazníka scény uzavřená jako ztracená.
    $this->closed = function (string $title, CloseReason $reason = CloseReason::CustomerRejected): string {
        $job = Jobs::create($this->scene->company, $this->scene->customerId, $title);
        Appointments::ok(Jobs::run($this->scene->company, new OverrideJobStatus($job, JobStatus::Lost, 1, $reason)));

        return $job;
    };
});

/** @return array{jobs: list<array<string, mixed>>, note?: string, next_cursor?: string} */
function listedJobs(ToolOutcome $outcome): array
{
    expect($outcome->isError)->toBeFalse($outcome->text);
    $result = json_decode($outcome->text, true, flags: JSON_THROW_ON_ERROR);
    expect($result['source'])->toBe(ListJobsTool::NAME);

    return $result['body'];
}

/** @return list<string> */
function listedTitles(ToolOutcome $outcome): array
{
    return array_column(listedJobs($outcome)['jobs'], 'title');
}

it('bez argumentů vrátí otevřené i uzavřené zakázky zákazníka tahu od nejnovější, i založenou v tomto tahu', function () {
    $scene = $this->scene;
    $other = $scene->otherCustomer();
    $this->travelTo(Appointments::at('2026-11-10 23:30'));
    $closed = ($this->closed)('Starý kotel');
    BlindFake::knows($other->customerId, 'schválně jiný zákazník v argumentu: test hlídá, že zákazníka určí místnost tahu, ne model');
    $later = null;

    $outcome = ($this->list)(function () use ($scene, $other, &$later): array {
        $this->travelTo(Appointments::at('2026-11-11 00:30'));
        $later = Jobs::create($scene->company, $scene->customerId, 'Nová dlažba', 'Lipová 12, Brno');

        return ['customer_id' => $other->customerId, 'person_id' => $other->customerId];
    });

    expect(listedJobs($outcome))->toBe(['jobs' => [
        ['id' => $later, 'title' => 'Nová dlažba', 'status' => 'enquiry', 'has_address' => true, 'created_on' => '2026-11-11'],
        ['id' => $closed, 'title' => 'Starý kotel', 'status' => 'lost', 'has_address' => false, 'created_on' => '2026-11-10'],
        ['id' => $scene->jobId, 'title' => 'Koupelna Nováková', 'status' => 'enquiry', 'has_address' => false, 'created_on' => '2026-11-09'],
    ]])->and($outcome->text)->not->toContain('Lipová');
});

it('status vybere jen otevřené, nebo jen uzavřené', function () {
    ($this->closed)('Starý kotel');

    expect(listedTitles(($this->list)(['status' => 'open'])))->toBe(['Koupelna Nováková'])
        ->and(listedTitles(($this->list)(['status' => 'closed'])))->toBe(['Starý kotel'])
        ->and(($this->list)(['status' => 'hotové'])->isError)->toBeTrue();
});

it('cizí zakázku, zakázku ke kontrole ani založenou omylem neukáže s žádným filtrem', function (array $input) {
    $scene = $this->scene;
    $scene->otherCustomer();
    $held = Jobs::create($scene->company, $scene->customerId, 'Koupelna ke kontrole');
    $heldClosed = ($this->closed)('Koupelna ke kontrole, ztracená');
    foreach ([$held, $heldClosed] as $job) {
        Proposals::send($scene->company, new RaiseProposal('notice', 'room', HoldTurns::room($scene), ['text' => 'Zakázka ke kontrole.'], JobsUnderReview::key($job), about: About::noArea()->waiting()));
    }
    ($this->closed)('Koupelna omylem', CloseReason::CreatedByMistake);
    ($this->closed)('Koupelna v přízemí');

    $expected = ['open' => ['Koupelna Nováková'], 'closed' => ['Koupelna v přízemí']][$input['status'] ?? ''] ?? ['Koupelna v přízemí', 'Koupelna Nováková'];
    expect(listedTitles(($this->list)($input)))->toEqualCanonicalizing($expected);
})->with([
    'bez filtru' => [[]],
    'otevřené' => [['status' => 'open']],
    'uzavřené' => [['status' => 'closed']],
    'hledání' => [['query' => 'koupelna']],
    'hledání v uzavřených' => [['query' => 'koupelna', 'status' => 'closed']],
]);

it('query hledá bez ohledu na háčky a velikost písmen a výsledek jde od nejnovějšího, ne podle shody', function () {
    ($this->closed)('Svod na střeše GARÁŽE');
    $this->travelTo(Appointments::at('2026-11-10 10:00'));
    // Překlep v názvu je slabší shoda, ale novější zakázka.
    ($this->closed)('Vrata garážze');

    expect(listedTitles(($this->list)(['query' => 'garaze'])))->toBe(['Vrata garážze', 'Svod na střeše GARÁŽE'])
        ->and(listedTitles(($this->list)(['query' => 'garaze', 'status' => 'open'])))->toBe([])
        ->and(listedJobs(($this->list)(['query' => 'bazén'])))->toBe(['jobs' => [], 'note' => ListJobsTool::NOT_FOUND, 'jobs_without_query' => 3])
        ->and(listedJobs(($this->list)(['query' => 'bazén', 'status' => 'closed'])))->toBe(['jobs' => [], 'note' => ListJobsTool::NOT_FOUND, 'jobs_without_query' => 2]);
});

it('bez hledání je prázdný výběr věta o zadání, ne o hledání', function () {
    expect(listedJobs(($this->list)(['status' => 'closed'])))->toBe(['jobs' => [], 'note' => ListJobsTool::NOTHING]);
});

it('jiný pád názvu najde společný začátek slova, celé slovo v 1. pádě ne', function (string $title, string $word, string $start) {
    ($this->closed)($title);

    expect(listedTitles(($this->list)(['query' => $word])))->toBe([])
        ->and(listedTitles(($this->list)(['query' => $start])))->toBe([$title]);
})->with([['Výměna kotle', 'kotel', 'kot'], ['Výroba stolu', 'stůl', 'sto'], ['Zateplení domu', 'dům', 'dom']]);

it('query najde zakázku i podle adresy a adresu neprozradí', function () {
    $jobs = array_map(fn (string $address): string => Jobs::create($this->scene->company, $this->scene->customerId, 'Výměna baterie', $address), ['Lipová 12, Brno', 'Dlouhá 5, Brno']);

    $outcome = ($this->list)(['query' => 'Lipová']);

    expect(array_column(listedJobs($outcome)['jobs'], 'id'))->toBe([$jobs[0]])
        ->and($outcome->text)->not->toContain('Lipov')->not->toContain('Brno');
});

it('zákazník s 50 zakázkami: stránky ukážou každou právě jednou, i když vznikly ve stejnou chvíli', function () {
    $jobs = [$this->scene->jobId, ...array_map(fn (int $n): string => Jobs::create($this->scene->company, $this->scene->customerId, "Byt {$n}"), range(1, 49))];
    $seen = [];
    // Prázdné texty znamenají totéž co vynechané argumenty.
    $cursor = '';
    $pages = 0;

    do {
        $page = listedJobs(($this->list)(['query' => '', 'cursor' => $cursor]));
        $seen = [...$seen, ...array_column($page['jobs'], 'id')];
        $cursor = $page['next_cursor'] ?? '';
        BlindFake::knows($cursor, 'next_cursor z předchozí stránky, z dřívějšího tahu');
        $pages++;
    } while ($cursor !== '' && $pages < 10);

    expect($pages)->toBe(50 / ListJobsTool::PAGE)
        ->and($seen)->toHaveCount(50)
        ->and($seen)->toEqualCanonicalizing($jobs);
});

it('kurzor platí jen zákazníkovi a dotazu, pro který vznikl', function () {
    foreach (range(1, ListJobsTool::PAGE) as $n) {
        Jobs::create($this->scene->company, $this->scene->customerId, "Byt {$n}");
    }
    $this->scene->otherCustomer('+420602111222');
    $cursor = listedJobs(($this->list)())['next_cursor'];
    BlindFake::knows($cursor, 'schválně kurzor, který patří jinému zákazníkovi nebo dotazu');
    BlindFake::knows($cursor.'x', 'schválně zkomolený kurzor');

    foreach ([($this->list)(['cursor' => $cursor], '602111222'), ($this->list)(['cursor' => $cursor, 'status' => 'open']), ($this->list)(['cursor' => $cursor, 'query' => 'byt']), ($this->list)(['cursor' => $cursor.'x'])] as $outcome) {
        expect($outcome->isError)->toBeTrue()->and($outcome->text)->toContain('nic se nenačetlo')->not->toContain('Koupelna')->not->toContain('Byt');
    }
    expect(listedTitles(($this->list)(['cursor' => $cursor])))->toHaveCount(1);
});

it('v místnosti bez člověka vrátí prázdný seznam', function () {
    $a = Companies::create('Novák podlahy');
    Jobs::create($a, (string) Rooms::sms($a, '+420777123456', 'Dobrý den.')->senderPersonId);
    $room = (string) Rooms::sms($a, null, 'Jak to vypadá s mou zakázkou?')->roomId;
    FakeModel::swap([Reply::withToolCall(ListJobsTool::NAME, [], id: 'call_jobs'), Reply::withText('Předám to.'), ReplyTurns::forcedFails()]);
    Turns::run($a, $room);

    expect(listedJobs(RecordingDecision::output('call_jobs')))->toBe(['jobs' => []]);
});

it('hovor má tentýž nástroj: stará zakázka nese datum s rokem a plná stránka se vejde do stropu výsledku', function () {
    PhoneTestMode::register();
    foreach (range(1, ListJobsTool::PAGE) as $n) {
        Jobs::create($this->scene->company, $this->scene->customerId, "Byt {$n}: výměna termostatické baterie a odpadu ve sprše, 2. patro");
    }
    $this->travelTo(Appointments::at('2028-11-09 10:00'));

    $outcome = ($this->list)(mode: AssistantMode::Phone);
    $page = listedJobs($outcome);

    expect($page['jobs'])->toHaveCount(ListJobsTool::PAGE)
        ->and($page['jobs'][0])->toHaveKeys(['id', 'title', 'status', 'has_address', 'created_on'])->toHaveCount(5)
        ->and($page['jobs'][0]['created_on'])->toBe('2026-11-09')
        ->and(mb_strlen($outcome->text))->toBeLessThan(CustomerToolMemory::policy()->resultChars)
        ->and(array_map(fn ($tool) => $tool->name(), app(TurnTools::class)->forMode(AssistantMode::Phone)))->toContain(ListJobsTool::NAME);
});

const LISTED_TIME = '2026-11-11T09:00:00+01:00';

it('uzavřená zakázka z list_jobs nepřijme termín ani zápis', function (string $tool, array $input) {
    $job = ($this->closed)('Starý kotel');
    BlindFake::knows($job, 'uzavřená zakázka, kterou model zná z list_jobs dřívějšího tahu');
    $before = [Jobs::load($this->scene->company, $job)->getAttributes(), Jobs::count($this->scene->company), Jobs::count($this->scene->company, 'appointments')];
    $room = HoldTurns::room($this->scene);
    FakeModel::swap([Reply::withToolCall($tool, [...$input, 'job_id' => $job], id: 'call_write'), Reply::withText('Podívám se.'), ReplyTurns::forcedFails()]);
    Turns::run($this->scene->company, $room);

    $outcome = RecordingDecision::output('call_write');
    expect($outcome->text)->toStartWith(CustomerJobs::NOT_OPEN)
        ->and([Jobs::load($this->scene->company, $job)->getAttributes(), Jobs::count($this->scene->company), Jobs::count($this->scene->company, 'appointments')])->toBe($before);
})->with([
    'podržení termínu' => [CreateAppointmentTool::NAME, ['kind' => 'survey', 'parts' => [['starts_at' => LISTED_TIME, 'ends_at' => '2026-11-11T10:00:00+01:00']], 'title' => null]],
    'volné časy' => [FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-12']],
    'přesun termínu' => [ChangeAppointmentTimeTool::NAME, ['starts_at' => LISTED_TIME, 'parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']]]],
    'zrušení termínu' => [CancelAgreedTimeTool::NAME, ['starts_at' => LISTED_TIME]],
    'odvolání žádosti' => [WithdrawHeldTimeTool::NAME, ['starts_at' => LISTED_TIME]],
    'adresa' => [SaveJobAddressTool::NAME, ['address' => 'Dlouhá 5, Praha']],
    'zápis poptávky' => [UpdateEnquiryBriefTool::NAME, ['about' => 'Zase teče.', 'open' => '']],
    'odkaz na nabídku' => [SendQuoteAcceptanceLinkTool::NAME, []],
]);
