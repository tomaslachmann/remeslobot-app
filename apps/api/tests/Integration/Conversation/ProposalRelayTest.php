<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Conversation\Stream\ConversationStream;
use App\Domain\Events\EventConsumers;
use App\Domain\Files\Files;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\Files\FileFixtures;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Nový návrh mimo rozhovor (#615): členové firmy dostanou ve streamu zprávu `proposal_raised`, ať
 * si obnoví výpis návrhů. Zpráva neodejde členovi jiné firmy, návrh nad rozhovorem ji nedostane
 * a gateway návrh neshodí. Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

const RELAY_NOTICE = 'Nováková chce novou práci: koupelna, Dlouhá 12, +420777123456.';

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    FileFixtures::bindRetention();
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Proposals::tradesman($this->company);
    RecordingStream::install();
    app(EventConsumers::class)->run();
});

/** Doběhne log událostí a zapomene, co stream dosud dostal: test vidí jen další návrh. */
function relayDrained(): void
{
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
    RecordingStream::$published = [];
}

function relayNotice(Company $company, string $subjectType, string $subjectId): string
{
    return Proposals::id(Proposals::raise($company, 'notice', ['text' => RELAY_NOTICE], $subjectId, subjectType: $subjectType));
}

/** @return list<array{string, string, array<string, mixed>}> firma, příjemce a zpráva, seřazené podle příjemce */
function relayPublished(): array
{
    $sent = array_map(fn (array $message) => [$message['company'], $message['user'], $message['message']], RecordingStream::$published);
    usort($sent, fn (array $a, array $b) => $a[1] <=> $b[1]);

    return $sent;
}

/** @param list<string> $users */
function relayExpected(Company $company, array $users): array
{
    sort($users);

    return array_map(fn (string $user) => [$company->id, $user, ['type' => 'proposal_raised']], $users);
}

it('návrh mimo rozhovor dostane každý aktivní člen firmy jednou a nenese nic než druh', function (string $subjectType, Closure $subject) {
    $colleague = Proposals::tradesman($this->company);
    [$subjectId, $extraMembers] = $subject($this->company);
    relayDrained();

    relayNotice($this->company, $subjectType, $subjectId);
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect(relayPublished())->toBe(relayExpected($this->company, [$this->owner, $colleague, ...$extraMembers]))
        ->and(RecordingStream::$published)->toContainNoPersonalData([RELAY_NOTICE, '+420777123456', 'Dlouhá 12']);
})->with([
    'místnost' => ['room', fn (Company $company) => [Proposals::room($company), []]],
    'termín' => ['appointment', function (Company $company) {
        $scene = Appointments::scene($company);

        return [$scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00')), [$scene->workerId]];
    }],
    'soubor' => ['file', fn (Company $company) => [
        app(Files::class)->storeIncoming(Actor::system($company->id), FileFixtures::stream(FileFixtures::png()), 'person', People::create($company, 'Zákazník', '+420602111222'), 'communication'),
        [],
    ]],
]);

it('zpráva neodejde členovi jiné firmy, ani opačným směrem', function () {
    $other = Companies::create('Novák instalace');
    $stranger = Proposals::tradesman($other);
    $room = Proposals::room($this->company);
    $otherRoom = Proposals::room($other);
    relayDrained();

    relayNotice($this->company, 'room', $room);
    app(EventConsumers::class)->run();
    expect(relayPublished())->toBe(relayExpected($this->company, [$this->owner]));
    RecordingStream::$published = [];

    relayNotice($other, 'room', $otherRoom);
    app(EventConsumers::class)->run();
    expect(relayPublished())->toBe(relayExpected($other, [$stranger]));
});

it('člen dvou firem dostane zprávu jen za firmu, ve které návrh vznikl', function () {
    $other = Companies::create('Novák instalace');
    $both = Companies::memberOfBoth($this->company, $other);
    $otherOwner = Proposals::tradesman($other);
    $room = Proposals::room($other);
    relayDrained();

    relayNotice($other, 'room', $room);
    app(EventConsumers::class)->run();

    expect(relayPublished())->toBe(relayExpected($other, [$both->id, $otherOwner]));
});

it('pozvaný člen, který členství ještě nepřijal, zprávu nedostane', function () {
    $invited = Proposals::tradesman($this->company);
    DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $invited)->update(['state' => 'pending']);
    $room = Proposals::room($this->company);
    relayDrained();

    relayNotice($this->company, 'room', $room);
    app(EventConsumers::class)->run();

    expect(relayPublished())->toBe(relayExpected($this->company, [$this->owner]));
});

it('návrh nad rozhovorem zprávu nedostane: vlastníkovi přijde jen entry_added, kolegovi nic', function () {
    Proposals::tradesman($this->company);

    Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Mám napsat Novákové?', 'options' => ['ano', 'ne']], $this->owner, subjectType: 'conversation');
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect(RecordingStream::messages())->toBe(['entry_added:1'])
        ->and(RecordingStream::$published[0]['user'])->toBe($this->owner);
});

it('opakovaný běh konzumentů ani jiná událost návrhu zprávu nepošle podruhé', function () {
    $room = Proposals::room($this->company);
    relayDrained();
    $proposal = relayNotice($this->company, 'room', $room);
    app(EventConsumers::class)->run();
    expect(RecordingStream::messages())->toBe(['proposal_raised']);
    RecordingStream::$published = [];

    app(EventConsumers::class)->run();
    $answered = Proposals::answer($this->company, $this->owner, $proposal, ['acknowledged' => true]);
    app(EventConsumers::class)->run();

    expect($answered->ok())->toBeTrue()
        ->and(array_filter(RecordingStream::messages(), fn (string $message) => $message === 'proposal_raised'))->toBe([]);
});

it('gateway zprávu nepřevezme: návrh zůstává otevřený a log událostí jede dál', function () {
    RecordingStream::$accepts = false;
    $room = Proposals::room($this->company);
    relayDrained();

    $first = relayNotice($this->company, 'room', $room);
    app(EventConsumers::class)->run();
    $second = relayNotice($this->company, 'room', $room);
    app(EventConsumers::class)->run();

    expect(RecordingStream::messages())->toBe(['proposal_raised', 'proposal_raised'])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('proposals')->whereIn('id', [$first, $second])->where('status', 'pending')->count()))->toBe(2);
});

it('předání gateway neběží v transakci', function () {
    $room = Proposals::room($this->company);
    relayDrained();
    $stream = new class implements ConversationStream
    {
        /** @var list<int> */
        public array $levels = [];

        public function publish(string $companyId, string $userId, array $message): bool
        {
            $this->levels[] = DB::transactionLevel();

            return true;
        }
    };
    app()->instance(ConversationStream::class, $stream);

    relayNotice($this->company, 'room', $room);
    app(EventConsumers::class)->run();

    expect($stream->levels)->toBe([0]);
});
