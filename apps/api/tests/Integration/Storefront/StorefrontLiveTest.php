<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Channels\Storefront\StorefrontTransport;
use App\Domain\Rooms\Channels\Transports;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\Fluent\AssertableJson;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;
use Tests\TestCase;

uses(CleanDatabase::class);

beforeEach(function () {
    config(['services.gateway.storefront_url' => 'http://localhost:8080']);
    $this->withCredentials();
    Queue::fake();
});

/** @return array<string, string> */
function liveBrowser(TestCase $test, Company $company, string $body): array
{
    $url = '/'.$company->slug;
    $page = $test->call('GET', $url)->assertOk()->assertDontSee('/storefront-client.js');
    $cookies = liveCookies($page, []);
    preg_match('/name="_token" value="([^"]+)"/', $page->content(), $match);
    $sent = $test->withUnencryptedCookies($cookies)->post($url, ['_token' => $match[1], 'text' => $body])->assertStatus(303);
    $cookies = liveCookies($sent, $cookies);
    $test->withUnencryptedCookies($cookies);

    return $cookies;
}

/** Bez odpovědi (zákazníkovy vlastní zprávy v rozhovoru jsou, #1815) a bez dalších polí než klíč relace. */
function liveIdle(AssertableJson $json, bool $typing): AssertableJson
{
    return $json->where('typing', $typing)->where('messages', fn ($messages) => collect($messages)->every(fn (array $message): bool => $message['author']['kind'] === 'customer'))->whereType('session_key', 'string');
}

/**
 * Odpovědi v rozhovoru bez zákazníkových zpráv.
 *
 * @return list<array<string, mixed>>
 */
function liveReplies(TestResponse $response): array
{
    return array_values(array_filter($response->json('messages'), fn (array $message): bool => $message['author']['kind'] !== 'customer'));
}

/**
 * @param  array<string, string>  $cookies
 * @return array<string, string>
 */
function liveCookies(TestResponse $response, array $cookies): array
{
    foreach ($response->headers->getCookies() as $cookie) {
        $cookies[$cookie->getName()] = (string) $cookie->getValue();
    }

    return $cookies;
}

function liveInput(Company $company, string $body): RoomMessage
{
    return CompanyContext::run($company->id, fn () => RoomMessage::query()->where('body', $body)->sole());
}

it('výloha ukáže psaní během tahu a dočte jen celé odeslané zprávy po kurzoru', function () {
    $company = Companies::create('Výloha');
    liveBrowser($this, $company, 'Potřebuji opravit dveře.');
    $input = liveInput($company, 'Potřebuji opravit dveře.');
    $path = "/api/storefront/{$company->slug}/live";

    Turns::registerTestModules();
    FakeModel::swap([function () use ($path) {
        $this->getJson($path)->assertJson(fn (AssertableJson $json) => liveIdle($json, true));

        return Reply::withText('Mezivýsledek modelu.');
    }, ReplyTurns::forcedFails()]);
    Turns::run($company, $input->room_id);
    app()->bind(OutboundMessages::class, OutboundQueue::class);

    $send = fn () => Outbound::queued($company, Outbound::send($company, $input->room_id, new HandoffTemplate, InitiatedBy::Reply, $input->id));
    $first = $send();
    $second = $send();
    $dispatch = app(Dispatcher::class);
    $this->getJson($path)->assertJson(fn (AssertableJson $json) => liveIdle($json, false));

    // Později založená zpráva odejde první. Kurzor sleduje odeslání, ne vznik zprávy.
    $dispatch->dispatchQueued($company->id, $second->id);
    $initial = $this->getJson($path)->assertOk();
    ApiContract::matches($initial, 'GET', '/storefront/{slug}/live');
    expect(array_column(liveReplies($initial), 'id'))->toBe([$second->id])
        ->and(liveReplies($initial)[0]['text'])->toBe(Outbound::message($company, $second->id)->body);
    $initial->assertDontSee('Mezivýsledek modelu.');
    $cursor = liveReplies($initial)[0]['cursor'];

    $dispatch->dispatchQueued($company->id, $first->id);
    $latest = $this->getJson($path.'?after='.$cursor)->assertOk()->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $first->id);
    $this->getJson($path.'?after='.$latest->json('messages.0.cursor'))->assertJson(fn (AssertableJson $json) => liveIdle($json, false));
});

it('cookie nepustí k odpovědím jiné relace nebo firmy a podvrženou cookie Laravel odmítne', function () {
    [$company, $other] = Companies::two();
    $firstCookies = liveBrowser($this, $company, 'Vlastní vstup');
    $input = liveInput($company, 'Vlastní vstup');
    $reply = Outbound::queued($company, Outbound::send($company, $input->room_id, new HandoffTemplate, InitiatedBy::Reply, $input->id));
    app(Dispatcher::class)->dispatchQueued($company->id, $reply->id);
    $path = "/api/storefront/{$company->slug}/live";

    // Tatáž relace svou odpověď dostane, takže prázdné výsledky níž nejsou náhoda.
    expect(array_column(liveReplies($this->getJson($path)->assertOk()), 'id'))->toBe([$reply->id]);

    liveBrowser($this, $company, 'Jiný prohlížeč');
    $this->getJson($path.'?room_id='.$input->room_id)->assertJson(fn (AssertableJson $json) => liveIdle($json, false))
        ->assertDontSee('Vlastní vstup')->assertJsonCount(1, 'messages');
    expect(array_column(liveReplies($this->withUnencryptedCookies($firstCookies)->getJson($path)), 'id'))->toBe([$reply->id]);
    // V jiné firmě tato relace nepsala, živý kanál se jí neotevře.
    $this->getJson("/api/storefront/{$other->slug}/live")->assertNotFound();

    $cookieName = config('session.cookie');
    $this->withUnencryptedCookie($cookieName, $firstCookies[$cookieName].'x')->getJson($path)->assertNotFound();
});

it('kdo nic nenapsal, živý kanál nedostane: stránka bez skriptu, endpoint 404', function () {
    $company = Companies::create('Výloha');
    $page = $this->call('GET', '/'.$company->slug)->assertOk()->assertDontSee('storefront-live')->assertDontSee('/storefront-client.js');

    $this->withUnencryptedCookies(liveCookies($page, []))->getJson("/api/storefront/{$company->slug}/live")->assertNotFound();
});

it('po první zprávě stránka předá jméno z persony, shodné s oznámením AI', function () {
    $company = Companies::create('Výloha');
    DB::connection(Connections::OWNER)->table('companies')->where('id', $company->id)->update(['assistant_name' => 'Honza']);
    $url = '/'.$company->slug;

    liveBrowser($this, $company, 'Dobrý den.');

    $this->get($url)->assertOk()->assertSee('/storefront-client.js')->assertSee('data-assistant="Honza"', false);
});

it('„píše…“ svítí jen při čerstvém tahu pro zákazníka, ne při Hlídači ani po pádu workeru', function () {
    $company = Companies::create('Výloha');
    liveBrowser($this, $company, 'Kolik stojí podlaha?');
    $input = liveInput($company, 'Kolik stojí podlaha?');
    $path = "/api/storefront/{$company->slug}/live";
    $journal = app(TurnJournal::class);
    $start = fn (AssistantMode $mode) => $journal->start($company->id, $mode, RoomTurnSubject::NAME, $input->room_id, null, $input->id, 'test');

    $watcher = $start(AssistantMode::Watcher);
    $this->getJson($path)->assertJsonPath('typing', false);
    $journal->finish($watcher, TurnState::Done);

    $customer = $start(AssistantMode::Customer);
    $this->getJson($path)->assertJsonPath('typing', true);

    DB::connection(Connections::OWNER)->update("update assistant_turns set updated_at = now() - interval '121 seconds' where id = ?", [$customer->id]);
    $this->getJson($path)->assertJsonPath('typing', false);
});

it('stažená, nedoručená ani zadržená zpráva se ve výloze neukáže', function (string $case) {
    $company = Companies::create('Výloha');
    Outbound::registerTestModules();
    $now = Outbound::at($case === 'held' ? '2026-11-03 20:00' : '2026-11-03 10:00');
    liveBrowser($this, $company, 'Kdy přijedete?');
    $input = liveInput($company, 'Kdy přijedete?');
    if ($case === 'failed') {
        app()->bind(StorefrontTransport::class, fn () => new TestTransport('storefront'));
        app()->forgetInstance(Transports::class);
        TestTransport::$send = 'failed';
    }

    $reply = Outbound::queued($company, Outbound::send($company, $input->room_id, new ReminderTemplate, $case === 'failed' ? InitiatedBy::Reply : InitiatedBy::Assistant, $input->id));
    if ($case === 'withdrawn') {
        PaidRecheck::$paid = [$reply->id];
    }
    Outbound::dispatch($now->addMinute()->format('Y-m-d H:i'));

    $message = Outbound::message($company, $reply->id);
    expect($message->status)->toBe(match ($case) {
        'withdrawn' => OutboundStatus::Withdrawn,
        'failed' => OutboundStatus::Failed,
        'held' => OutboundStatus::Queued,
    });
    if ($case === 'held') {
        expect($message->held_until)->not->toBeNull();
    }
    $this->getJson("/api/storefront/{$company->slug}/live")->assertJson(fn (AssertableJson $json) => liveIdle($json, false));
})->with(['withdrawn', 'failed', 'held'])->after(fn () => Outbound::resetClock());

it('bez odpovědi v místnosti zákazník vidí jen svou zprávu', function () {
    $company = Companies::create('Výloha');
    liveBrowser($this, $company, 'Čekám na řemeslníka.');

    $live = $this->getJson("/api/storefront/{$company->slug}/live")->assertJson(fn (AssertableJson $json) => liveIdle($json, false))->assertJsonCount(1, 'messages');

    expect($live->json('messages.0.text'))->toBe('Čekám na řemeslníka.')->and($live->json('messages.0.author.kind'))->toBe('customer');
});

it('dotazování nad limit relace dostane 429 a formulář dál běží', function () {
    $company = Companies::create('Výloha');
    $cookies = liveBrowser($this, $company, 'První zpráva.');
    $path = "/api/storefront/{$company->slug}/live";

    for ($i = 0; $i < 240; $i++) {
        $this->getJson($path)->assertOk();
    }
    $limited = $this->getJson($path)->assertStatus(429);
    ApiContract::matches($limited, 'GET', '/storefront/{slug}/live');

    $page = $this->withUnencryptedCookies($cookies)->get('/'.$company->slug)->assertOk();
    preg_match('/name="_token" value="([^"]+)"/', $page->content(), $match);
    $this->post('/'.$company->slug, ['_token' => $match[1], 'text' => 'Druhá zpráva.'])->assertStatus(303);
});

it('bez platné relace se dotazy počítají podle adresy, nová cookie nový limit nedá', function () {
    $company = Companies::create('Výloha');
    $path = "/api/storefront/{$company->slug}/live";

    for ($i = 0; $i < 30; $i++) {
        $this->getJson($path)->assertNotFound();
    }

    $this->withUnencryptedCookie((string) config('session.cookie'), 'podvrzena'.str_repeat('x', 31))->getJson($path)->assertStatus(429);
});

it('klíč relace pro stropy je stabilní, ID relace neprozradí a každá relace má svůj', function () {
    $company = Companies::create('Výloha');
    $firstCookies = liveBrowser($this, $company, 'První prohlížeč.');
    $path = "/api/storefront/{$company->slug}/live";
    $key = $this->getJson($path)->assertOk()->json('session_key');
    expect($key)->toMatch('/\A[0-9a-f]{64}\z/')->not->toContain($firstCookies[config('session.cookie')]);

    // Další odpověď relaci znovu vydá; klíč se nemění.
    $this->get('/'.$company->slug)->assertOk();
    $this->getJson($path)->assertJsonPath('session_key', $key);

    liveBrowser($this, $company, 'Druhý prohlížeč.');
    expect($this->getJson($path)->assertOk()->json('session_key'))->not->toBe($key);
});

/**
 * Autor jediné odeslané zprávy výlohy, jak ho dostane gateway.
 *
 * @return array{kind: string, name: string}
 */
function liveAuthor(TestCase $test, Company $company, string $path, Closure $queue): array
{
    liveBrowser($test, $company, 'Kdy přijedete?');
    $input = liveInput($company, 'Kdy přijedete?');
    $message = $queue($input);
    app(Dispatcher::class)->dispatchQueued($company->id, $message->id);
    $response = $test->getJson($path)->assertOk();
    ApiContract::matches($response, 'GET', '/storefront/{slug}/live');
    expect(array_column(liveReplies($response), 'id'))->toBe([$message->id]);

    return liveReplies($response)[0]['author'];
}

it('zprávu, kterou řemeslník napsal sám, výloha podepíše jeho jménem', function () {
    $company = Companies::create('Výloha');
    $tradesman = Actor::tradesman($company->id, Proposals::namedTradesman($company, 'Jan Hájek'));
    app()->bind(OutboundMessages::class, OutboundQueue::class);

    $author = liveAuthor($this, $company, "/api/storefront/{$company->slug}/live", function (RoomMessage $input) use ($company, $tradesman) {
        $written = app(TradesmanMessages::class)->write($tradesman, $input->room_id, 'Přijedu v 8.', 'storefront', 'test:own');

        return Outbound::queued($company, $written);
    });

    expect($author)->toBe(['kind' => 'tradesman', 'name' => 'Jan Hájek']);
});

it('zprávu parťáka výloha podepíše jménem persony', function () {
    $company = Companies::create('Výloha');
    app()->bind(OutboundMessages::class, OutboundQueue::class);

    $author = liveAuthor($this, $company, "/api/storefront/{$company->slug}/live", fn (RoomMessage $input) => Outbound::queued(
        $company,
        Outbound::send($company, $input->room_id, new HandoffTemplate, InitiatedBy::Reply, $input->id),
    ));

    expect($author)->toBe(['kind' => 'assistant', 'name' => 'Bára']);
});

it('zprávu z diktátu, kterou řemeslník schválil, výloha podepíše jeho jménem a bez označení AI', function () {
    $company = Companies::create('Výloha');
    $approver = Proposals::namedTradesman($company, 'Jan Hájek');
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    FixedTurnOrigins::allow(InitiatedBy::Tradesman);

    $author = liveAuthor($this, $company, "/api/storefront/{$company->slug}/live", function (RoomMessage $input) use ($company, $approver) {
        $proposal = Proposals::approval($company, $input->room_id, ['type' => 'customer_reply', 'input' => [
            'initiated_by' => 'tradesman', 'reply' => ['text' => 'Přijedu v 8.'], 'reply_to_input_id' => null,
        ]]);
        Proposals::answer($company, $approver, $proposal, ['decision' => 'approve']);
        app(EventConsumers::class)->run();
        $sent = array_values(array_filter(Outbound::outgoing($company, $input->room_id), fn (RoomMessage $message) => $message->proposal_id === $proposal));
        expect($sent)->toHaveCount(1)->and($sent[0]->author_kind)->toBe(AuthorKind::Tradesman);

        return $sent[0];
    });

    expect($author)->toBe(['kind' => 'tradesman', 'name' => 'Jan Hájek']);
});

it('odpověď Báry v rozhovoru se zákazníkem, kterou řemeslník schválil, zůstává zprávou Báry', function () {
    $company = Companies::create('Výloha');
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    FixedTurnOrigins::allow(InitiatedBy::Reply);

    $author = liveAuthor($this, $company, "/api/storefront/{$company->slug}/live", function (RoomMessage $input) use ($company) {
        $proposal = Proposals::approval($company, $input->room_id, ['type' => 'customer_reply', 'input' => [
            'initiated_by' => 'reply', 'reply' => ['text' => 'Přijedu v 8.'], 'reply_to_input_id' => $input->id,
        ]]);
        Proposals::answer($company, Proposals::tradesman($company), $proposal, ['decision' => 'approve']);
        app(EventConsumers::class)->run();

        return array_values(array_filter(Outbound::outgoing($company, $input->room_id), fn (RoomMessage $message) => $message->proposal_id === $proposal))[0];
    });

    expect($author)->toBe(['kind' => 'assistant', 'name' => 'Bára']);
});
