<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\Channels\Storefront\StorefrontMessages;
use App\Domain\Rooms\Channels\Storefront\StorefrontReplies;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Šev 1 (#1113, D4): co přichází od zákazníka, se po sloučení lidí neodmítá, ale vede na výsledného člověka
 * (rozhodnutí koordinátora 21. 11. 2026), a sloučení řemeslníkovi řekne, co zůstalo bez odpovědi.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | příjem s ID sloučeného (relace výlohy, autor i člověk místnosti) | zpráva v místnosti výsledného s jeho autorstvím, sloučenému místnost nevznikne |
 * | relace výlohy sloučeného čte odpovědi | místnost výsledného a odpovědi na vstupy relace i po sloučení |
 * | sloučení člověka s nezodpovězenými zprávami | výsledek nese `unanswered_ids`; bez místnosti prázdné |
 * | příjem s autorem sloučeným do člověka s vyšším ID než člověk místnosti | zamkne lidi podle ID výsledných, ne podle vstupu |
 * | strop brány rozhodnutý v rozsahu sloučeného | akce se starým ID skončí `person_merged` s výsledným, jiný zákazník `outside_ceiling_scope` |
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/** @return array{0: Company, 1: string, 2: string} firma, sloučený a výsledný */
function inboundMerged(): array
{
    $company = Companies::create('Hájek podlahy');

    return [$company, People::create($company, 'Jana H.', '+420777000222'), People::create($company, 'Jana Horáková', '+420777000111')];
}

/** Místnosti podle člověka (`person_id` => počet zpráv). */
function inboundRooms(Company $company): array
{
    return DB::connection(Connections::OWNER)->table('rooms')->where('rooms.company_id', $company->id)->whereNotNull('person_id')
        ->leftJoin('room_messages', 'room_messages.room_id', '=', 'rooms.id')->groupBy('rooms.person_id')
        ->selectRaw('rooms.person_id, count(room_messages.id) as messages')->pluck('messages', 'person_id')->all();
}

it('příjem s ID sloučeného skončí v místnosti výsledného a sloučenému místnost nevznikne', function (Closure $receive) {
    [$company, $from, $into] = inboundMerged();
    People::merge($company, $from, $into);

    $result = $receive($company, strtoupper($from));

    expect($result['author'])->toBe($into)
        ->and(inboundRooms($company))->toBe([$into => 1])
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->where('company_id', $company->id)->value('author_person_id'))->toBe($into);
})->with([
    'relace výlohy' => [function (Company $company, string $from) {
        $received = Rooms::receive($company, new IncomingMessage('storefront', 'storefront', (string) Str::uuid7(), 'Ještě jedna věc.', senderPersonId: $from));

        return ['author' => $received->senderPersonId];
    }],
    'autor i člověk místnosti' => [function (Company $company, string $from) {
        $result = CompanyActions::run($company, new ReceiveMessage('storefront', 'storefront', (string) Str::uuid7(), 'Ještě jedna věc.', authorPersonId: $from, roomPersonId: $from));

        return ['author' => $result->data['author_person_id']];
    }],
]);

it('relace výlohy sloučeného dostane odpovědi z místnosti výsledného, i na vstup ze staré místnosti', function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $company = Companies::create('Hájek podlahy');
    $input = app(StorefrontMessages::class)->receive($company->id, 'relace-a', 'Kolik stojí podlaha?');
    $from = (string) $input->senderPersonId;
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $target = (string) Rooms::sms($company, '+420777000111', 'Dobrý den.')->roomId;
    $before = Outbound::queued($company, Outbound::send($company, (string) $input->roomId, new HandoffTemplate, InitiatedBy::Reply, $input->messageId));
    app(Dispatcher::class)->dispatchQueued($company->id, $before->id);
    People::merge($company, $from, $into);
    // Výloha od #1871 ukazuje i vlastní zprávu zákazníka (vstup), ne jen odpovědi.
    // Odpověď na vstup, který sloučení přesunulo, vznikne v místnosti výsledného.
    $after = Outbound::queued($company, Outbound::send($company, (string) $input->roomId, new HandoffTemplate, InitiatedBy::Reply, $input->messageId, 'test:after'));
    app(Dispatcher::class)->dispatchQueued($company->id, $after->id);

    $replies = app(StorefrontReplies::class)->since($company->id, 'relace-a', '0:0');

    expect($replies['room_id'])->toBe($target)
        ->and(array_column($replies['messages'], 'id'))->toBe([(string) $input->messageId, $before->id, $after->id])
        ->and(app(StorefrontReplies::class)->since($company->id, 'relace-b', '0:0'))->toBe(['room_id' => null, 'messages' => []]);
});

it('sloučení vrátí nezodpovězené zprávy sloučeného, jako přiřazení místnosti', function () {
    [$company, $from, $into] = inboundMerged();
    $first = Rooms::sms($company, '+420777000222', 'Dobrý den.');
    $second = Rooms::sms($company, '+420777000222', 'Ozvete se?');
    $lonely = People::create($company, 'Petr Malý', '+420777000333');
    $tradesman = Actor::tradesman($company->id, Proposals::tradesman($company));

    $merged = CompanyActions::run($company, new MergePersons($from, $into), actor: $tradesman);
    $withoutRoom = CompanyActions::run($company, new MergePersons($lonely, $into), actor: $tradesman);

    expect($merged->data['unanswered_ids'])->toBe([$first->messageId, $second->messageId])
        ->and($withoutRoom->data['unanswered_ids'])->toBe([]);
});

it('strop brány v rozsahu sloučeného pustí akci se starým ID ke stráži, jiného zákazníka ne', function () {
    [$company, $from, $into] = inboundMerged();
    $other = People::create($company, 'Petr Malý', '+420777000333');
    // Brána rozhodla pro sloučeného ještě před sloučením (obnova tahu, závod se sloučením).
    $member = Companies::user();
    Companies::addMember($company, $member);
    $assistant = Actor::assistantFor($company->id, $member->id)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, $from, true));
    GrantedAreas::install(true);
    People::merge($company, $from, $into);

    $merged = CompanyActions::run($company, new CreateJob(strtoupper($from), 'Koupelna'), actor: $assistant);
    $foreign = CompanyActions::run($company, new CreateJob($other, 'Koupelna'), actor: $assistant);

    expect($merged->rejectionCode(''))->toBe(UnmergedPerson::MERGED)
        ->and($merged->data['person_id'])->toBe($into)
        ->and($foreign->rejectionCode(''))->toBe(VerdictCeiling::OUTSIDE_SCOPE)
        ->and(CompanyActions::count($company, 'jobs'))->toBe(0);
});

// Review #1372, L1: autor A je sloučený do C a píše za zákazníka B, A < B < C. Příjem zamkne B a C podle ID; kdyby šel
// po cestě sloučení (A, C, pak B), držel by C a čekal na B, zatímco sloučení B a C drží B a čeká na C.
it('příjem zamkne výsledné lidi podle ID, ne podle cesty sloučení ze vstupu', function () {
    $company = Companies::create('Hájek podlahy');
    [$author, $customer, $into] = [People::create($company, 'Petr', '+420777000111'), People::create($company, 'Jana', '+420777000222'), People::create($company, 'Petr Malý', '+420777000333')];
    expect([$author, $customer, $into])->toBe(collect([$author, $customer, $into])->sort()->values()->all());
    People::merge($company, $author, $into);
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();

    try {
        $owner->select('select id from persons where id = ? for update', [$customer]);
        $process = AppProcess::start(<<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'merged_inbound_order'");
            $result = app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::system($argv[1]),
                new App\Domain\Rooms\Actions\ReceiveMessage('storefront', 'storefront', $argv[4], 'Píšu za Janu.', authorPersonId: $argv[2], roomPersonId: $argv[3]),
            );
            echo json_encode(['author' => $result->data['author_person_id'] ?? null]);
            PHP, [$company->id, $author, $customer, (string) Str::uuid7()]);
        AppProcess::waitUntilBlocked('merged_inbound_order', 1, [$process]);
        // Příjem čeká na B a výsledného C ještě nedrží.
        expect($owner->select('select id from persons where id = ? for update skip locked', [$into]))->toHaveCount(1);
    } finally {
        $owner->rollBack();
    }

    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(json_decode($process->getOutput(), true))->toBe(['author' => $into]);
});
