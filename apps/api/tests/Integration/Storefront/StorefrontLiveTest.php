<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApiContract;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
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
    $page = $test->call('GET', $url)->assertOk()->assertSee('/storefront-client.js');
    $cookies = [];
    foreach ($page->headers->getCookies() as $cookie) {
        $cookies[$cookie->getName()] = $cookie->getValue();
    }
    preg_match('/name="_token" value="([^"]+)"/', $page->content(), $match);
    $test->withUnencryptedCookies($cookies)->post($url, ['_token' => $match[1], 'text' => $body])->assertStatus(303);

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
        $this->getJson($path)->assertExactJson(['typing' => true, 'messages' => []]);

        return Reply::withText('Mezivýsledek modelu.');
    }]);
    Turns::run($company, $input->room_id);
    app()->bind(OutboundMessages::class, OutboundQueue::class);

    $send = fn () => Outbound::queued($company, Outbound::send($company, $input->room_id, new HandoffTemplate, InitiatedBy::Reply, $input->id));
    $first = $send();
    $second = $send();
    $dispatch = app(Dispatcher::class);
    $this->getJson($path)->assertExactJson(['typing' => false, 'messages' => []]);

    // Později založená zpráva odejde první. Kurzor sleduje odeslání, ne vznik zprávy.
    $dispatch->dispatchQueued($company->id, $second->id);
    $initial = $this->getJson($path)->assertOk()->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $second->id);
    ApiContract::matches($initial, 'GET', '/storefront/{slug}/live');
    $initial->assertJsonPath('messages.0.text', Outbound::message($company, $second->id)->body)
        ->assertDontSee('Mezivýsledek modelu.');
    $cursor = $initial->json('messages.0.cursor');

    $dispatch->dispatchQueued($company->id, $first->id);
    $latest = $this->getJson($path.'?after='.$cursor)->assertOk()->assertJsonCount(1, 'messages')->assertJsonPath('messages.0.id', $first->id);
    $this->getJson($path.'?after='.$latest->json('messages.0.cursor'))->assertExactJson(['typing' => false, 'messages' => []]);
});

it('cookie nepustí k odpovědím jiné relace nebo firmy a podvrženou cookie Laravel odmítne', function () {
    [$company, $other] = Companies::two();
    $firstCookies = liveBrowser($this, $company, 'Vlastní vstup');
    $input = liveInput($company, 'Vlastní vstup');
    $reply = Outbound::queued($company, Outbound::send($company, $input->room_id, new HandoffTemplate, InitiatedBy::Reply, $input->id));
    app(Dispatcher::class)->dispatchQueued($company->id, $reply->id);
    $path = "/api/storefront/{$company->slug}/live";

    liveBrowser($this, $company, 'Jiný prohlížeč');
    $this->getJson($path.'?room_id='.$input->room_id)->assertExactJson(['typing' => false, 'messages' => []]);
    $this->withUnencryptedCookies($firstCookies)->getJson("/api/storefront/{$other->slug}/live")->assertExactJson(['typing' => false, 'messages' => []]);

    $cookieName = config('session.cookie');
    $this->withUnencryptedCookie($cookieName, $firstCookies[$cookieName].'x')->getJson($path)->assertNotFound();
});
