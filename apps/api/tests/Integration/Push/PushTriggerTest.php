<?php

use App\Domain\AccessGrants\Actions\RevokeAccess;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\PhoneContact\PhoneContactQuestion;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Push\Consumers\NotifyTradesman;
use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Push\PushMessage;
use App\Domain\Push\SendPush;
use App\Domain\Users\Actions\RegisterDevice;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Push\FakePushGateway;
use Tests\Support\Push\NotificationsGrant;

/*
 * Push řemeslníkovi z workeru (#1143): návrhy vzniklé v jednom okně zabzučí jednou se shrnutím, otázky
 * jednoho zákazníka jsou jedna skupina, nástupce nahradí oznámení předchůdce a návrh z vlastního
 * rozhovoru uživatele se mu nepushuje. Poskytovatel je fake brána, nic se skutečně neodesílá.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->ios = new FakePushGateway('ios');
    app()->instance(PushGateways::class, new PushGateways([$this->ios, new FakePushGateway('android')]));
    $this->company = Companies::create('Elektro Novák');
    $this->userId = Proposals::tradesman($this->company);
    $device = (string) Str::uuid7();
    app(Actions::class)->run(Actor::user($this->userId), new RegisterDevice($device, 'ios', 'token-1'), 'device-'.$device);
    NotificationsGrant::give($this->company->id, $this->userId);
    // Kurzor konzumenta začíná „teď“: zpracovat vše, co předcházelo, než návrhy vzniknou.
    app(EventConsumers::class)->run();
});

/** Zákazník, který napsal z čísla `$phone`, pod jménem `$name`; vrátí ID místnosti. */
function namedRoom(object $test, string $phone, string $name): string
{
    $room = Proposals::room($test->company, $phone);
    DB::connection(Connections::OWNER)->table('persons')->where('company_id', $test->company->id)->whereNull('display_name')->update(['display_name' => $name]);

    return $room;
}

/** Zpracuje události a doběhne odeslání, které by po okně udělal worker. */
function sendWindow(object $test): void
{
    app(EventConsumers::class)->run();
    foreach (Queue::pushed(SendPush::class) as $job) {
        app()->call([$job, 'handle']);
    }
    Queue::fake();
}

/** @return list<PushMessage> */
function pushed(object $test): array
{
    return array_column($test->ios->sent, 'message');
}

it('tři věci naráz zabzučí jednou se shrnutím a jeden job na okno', function () {
    $room = namedRoom($this, '+420777111111', 'Jana Nováková');
    foreach (['Kapající kohoutek.', 'Zítra v devět.', 'Pošli cenu.'] as $text) {
        Proposals::raise($this->company, 'notice', ['text' => $text], $room, key: (string) Str::uuid7());
    }

    app(EventConsumers::class)->run();
    Queue::assertPushed(SendPush::class, 1);
    foreach (Queue::pushed(SendPush::class) as $job) {
        app()->call([$job, 'handle']);
    }

    $messages = pushed($this);
    expect($messages)->toHaveCount(1)
        ->and($messages[0]->title)->toBe('Jana Nováková')
        ->and($messages[0]->body)->toStartWith('Kapající kohoutek.')
        ->and($messages[0]->body)->not->toContain('Čeká na tebe')
        ->and($messages[0]->collapseKey)->toStartWith('customer:')
        ->and($messages[0]->category)->toBe('proposals');
});

it('jedna věc nese větu, kategorii a akce svého druhu', function () {
    $room = namedRoom($this, '+420777111111', 'Jana Nováková');
    $id = Proposals::question($this->company, $room);

    sendWindow($this);

    [$message] = pushed($this);
    expect($message->title)->toBe('Jana Nováková')
        ->and($message->body)->toBe('Kdy můžeš k Novákům?')
        ->and($message->category)->toBe('question')
        ->and($message->actions)->toBe([['id' => 'option:0', 'title' => 'zítra'], ['id' => 'option:1', 'title' => 'v pátek']])
        ->and($message->data['proposal_id'])->toBe($id)
        ->and($message->data['room_id'])->toBe($room);
});

it('oznámení o termínu nese jméno zákazníka a čas jako v aplikaci', function () {
    $room = namedRoom($this, '+420777111111', 'Jana Nováková');
    Proposals::raise($this->company, 'notice', ['text' => 'Jana Nováková má potvrzený termín ve středu 11. listopadu v 9:00.'], $room);

    sendWindow($this);

    [$message] = pushed($this);
    expect($message->title)->toBe('Jana Nováková')
        ->and($message->body)->toBe('Jana Nováková má potvrzený termín ve středu 11. listopadu v 9:00.')
        ->and($message->category)->toBe('notice')
        ->and($message->actions)->toBe([['id' => 'acknowledge', 'title' => 'Beru na vědomí']]);
});

it('víc zákazníků naráz je jedno oznámení se jmény', function () {
    $first = namedRoom($this, '+420777111111', 'Jana Nováková');
    $second = namedRoom($this, '+420777222222', 'Petr Horák');
    Proposals::raise($this->company, 'notice', ['text' => 'Jedna.'], $first, key: (string) Str::uuid7());
    Proposals::raise($this->company, 'notice', ['text' => 'Dvě.'], $first, key: (string) Str::uuid7());
    Proposals::raise($this->company, 'notice', ['text' => 'Tři.'], $second, key: (string) Str::uuid7());

    sendWindow($this);

    $messages = pushed($this);
    expect($messages)->toHaveCount(1)
        ->and($messages[0]->title)->toBe('Bára ti dává vědět')
        ->and($messages[0]->body)->toBe('Jana Nováková (2), Petr Horák (1)')
        ->and($messages[0]->collapseKey)->toBe('digest:'.$this->company->id);
});

it('nástupce nahrazené otázky nahradí oznámení předchůdce stejným klíčem a nepřibude položka', function () {
    $room = namedRoom($this, '+420777111111', 'Jana Nováková');
    $old = Proposals::question($this->company, $room);
    sendWindow($this);

    $replacement = Proposals::make('question', ['kind' => 'text', 'text' => 'Odvezeš starý kotel?'], $room);
    Proposals::id(app(DomainProposals::class)->supersede(Actor::assistant($this->company->id), $old, $replacement));
    sendWindow($this);

    [$first, $second] = pushed($this);
    expect($second->collapseKey)->toBe($first->collapseKey)
        ->and($second->body)->toBe('Odvezeš starý kotel?')
        ->and($second->data['proposal_id'])->not->toBe($old);
});

it('další okno pošle oznámení se vším, co zákazníkovi čeká, a okno se po jobu zavře', function () {
    $room = namedRoom($this, '+420777111111', 'Jana Nováková');
    Proposals::raise($this->company, 'notice', ['text' => 'První.'], $room, key: (string) Str::uuid7());
    app(EventConsumers::class)->run();
    expect(Cache::has('push:window:'.$this->company->id))->toBeTrue();
    foreach (Queue::pushed(SendPush::class) as $job) {
        app()->call([$job, 'handle']);
    }
    expect(Cache::has('push:window:'.$this->company->id))->toBeFalse();
    Queue::fake();

    Proposals::raise($this->company, 'notice', ['text' => 'Druhá.'], $room, key: (string) Str::uuid7());
    sendWindow($this);

    $messages = pushed($this);
    expect($messages)->toHaveCount(2)
        ->and($messages[1]->body)->toStartWith('První.')
        ->and($messages[1]->collapseKey)->toBe($messages[0]->collapseKey);
});

it('návrh z rozhovoru uživatele s Bárou se mu nepushuje', function () {
    Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Napsat Novákové?'], $this->userId, subjectType: 'conversation');

    app(EventConsumers::class)->run();

    Queue::assertNotPushed(SendPush::class);
    expect(pushed($this))->toBe([]);
});

it('karta o SMS z čísla v kontaktech, kterou nezaložil rozhovor, se pushuje jen svému členovi: číslo ano, kódy možností ne', function () {
    $colleague = Proposals::tradesman($this->company);
    $device = (string) Str::uuid7();
    app(Actions::class)->run(Actor::user($colleague), new RegisterDevice($device, 'ios', 'token-2'), 'device-'.$device);
    NotificationsGrant::give($this->company->id, $colleague);
    $card = app(PhoneContactQuestion::class)->card($this->userId, '+420602111222', (string) Str::uuid7());
    Proposals::send($this->company, $card);

    sendWindow($this);

    [$message] = pushed($this);
    expect(array_column($this->ios->sent, 'token'))->toBe(['token-1'])
        ->and($message->title)->toBe('Bára')
        ->and($message->body)->toBe('Z čísla +420 602 111 222 mi přišla zpráva. Máš ho v kontaktech, ale mezi zákazníky ho neznám. Je to zákazník?')
        ->and($message->actions)->toBe([['id' => 'option:0', 'title' => 'Je to zákazník'], ['id' => 'option:1', 'title' => 'Je to soukromé']]);
});

it('karta stejného obsahu založená v tahu rozhovoru se nepushuje', function () {
    Proposals::raise($this->company, 'question', ['kind' => 'phone_contact', 'phone' => '+420602111222'], $this->userId, subjectType: 'conversation');

    app(EventConsumers::class)->run();

    Queue::assertNotPushed(SendPush::class);
});

it('člen bez zařízení s tokenem nic nedostane, členové s tokenem každý svůj push', function () {
    $second = Proposals::tradesman($this->company);
    $device = (string) Str::uuid7();
    app(Actions::class)->run(Actor::user($second), new RegisterDevice($device, 'ios', 'token-2'), 'device-'.$device);
    NotificationsGrant::give($this->company->id, $second);
    $withoutDevice = Proposals::tradesman($this->company);
    $room = namedRoom($this, '+420777111111', 'Jana Nováková');
    Proposals::raise($this->company, 'notice', ['text' => 'Ahoj.'], $room);

    sendWindow($this);

    expect(array_column($this->ios->sent, 'token'))->toEqualCanonicalizing(['token-1', 'token-2'])
        ->and($withoutDevice)->not->toBe($second);
});

it('člen, který oznámení odebral, push nedostane, kolegovi s povolenými přijde', function () {
    $second = Proposals::tradesman($this->company);
    $device = (string) Str::uuid7();
    app(Actions::class)->run(Actor::user($second), new RegisterDevice($device, 'ios', 'token-2'), 'device-'.$device);
    NotificationsGrant::give($this->company->id, $second);
    app(Actions::class)->run(Actor::tradesman($this->company->id, $this->userId), new RevokeAccess('notifications'));
    Proposals::raise($this->company, 'notice', ['text' => 'Ahoj.'], namedRoom($this, '+420777111111', 'Jana Nováková'));

    sendWindow($this);

    expect(array_column($this->ios->sent, 'token'))->toBe(['token-2']);
});

it('schválení nese akce schválit a zamítnout', function () {
    Proposals::registerTestModules();
    $room = namedRoom($this, '+420777111111', 'Jana Nováková');
    Proposals::approval($this->company, $room);

    sendWindow($this);

    [$message] = pushed($this);
    expect($message->category)->toBe('approval')
        ->and($message->body)->toBe('Poslat Novákovi odpověď?')
        ->and($message->actions)->toBe([['id' => 'approve', 'title' => 'Schválit'], ['id' => 'decline', 'title' => 'Zamítnout']])
        ->and($message->data['requires_signature'])->toBe('0');
});

it('otázka nabídne nejvýš tři akce', function () {
    $room = namedRoom($this, '+420777111111', 'Jana Nováková');
    Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Kdy?', 'options' => ['po', 'út', 'st', 'čt', 'pá']], $room);

    sendWindow($this);

    expect(array_column(pushed($this)[0]->actions, 'title'))->toBe(['po', 'út', 'st']);
});

/** Událost vzniku návrhu tak, jak ji dostane konzument. */
function raisedEvent(object $test, string $proposalId): StoredEvent
{
    return CompanyContext::run($test->company->id, fn () => app(EventLog::class)->latest(ProposalRaised::class, $proposalId)) ?? throw new LogicException('Událost nevznikla.');
}

it('opakované zpracování téže události okno otevře znovu, jiná událost do okna jen přibude', function () {
    $room = namedRoom($this, '+420777111111', 'Jana Nováková');
    $first = raisedEvent($this, Proposals::id(Proposals::raise($this->company, 'notice', ['text' => 'Jedna.'], $room, key: (string) Str::uuid7())));
    $second = raisedEvent($this, Proposals::id(Proposals::raise($this->company, 'notice', ['text' => 'Dvě.'], $room, key: (string) Str::uuid7())));
    $consumer = app(NotifyTradesman::class);

    CompanyContext::run($this->company->id, fn () => $consumer->handle($first));
    CompanyContext::run($this->company->id, fn () => $consumer->handle($second));
    Queue::assertPushed(SendPush::class, 1);

    // Zpracování první události se po výjimce opakuje: job po neprovedeném commitu nevznikl.
    CompanyContext::run($this->company->id, fn () => $consumer->handle($first));
    Queue::assertPushed(SendPush::class, 2);
    $since = Queue::pushed(SendPush::class)->map(fn (SendPush $job) => $job->since)->unique();
    expect($since)->toHaveCount(1);
});

it('návrh zpracovaný později posune začátek okna a započítá se', function () {
    $room = namedRoom($this, '+420777111111', 'Jana Nováková');
    $older = raisedEvent($this, Proposals::id(Proposals::raise($this->company, 'notice', ['text' => 'Starší.'], $room, key: (string) Str::uuid7())));
    $newer = raisedEvent($this, Proposals::id(Proposals::raise($this->company, 'notice', ['text' => 'Novější.'], $room, key: (string) Str::uuid7())));
    // Starší návrh vznikl dřív, jen se zpracuje později.
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $older->aggregateId)->update(['created_at' => DB::raw("created_at - interval '1 minute'")]);
    $consumer = app(NotifyTradesman::class);

    CompanyContext::run($this->company->id, fn () => $consumer->handle($newer));
    [, $newerSince] = NotifyTradesman::opened($this->company->id);
    CompanyContext::run($this->company->id, fn () => $consumer->handle($older));
    [, $since] = NotifyTradesman::opened($this->company->id);

    expect($since < $newerSince)->toBeTrue();
    Queue::assertPushed(SendPush::class, 1);
    foreach (Queue::pushed(SendPush::class) as $job) {
        app()->call([$job, 'handle']);
    }
    expect(pushed($this)[0]->body)->toStartWith('Starší.');
});
