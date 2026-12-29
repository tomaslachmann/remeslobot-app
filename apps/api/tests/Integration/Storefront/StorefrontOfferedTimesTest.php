<?php

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Booking\FreeWindow;
use App\Domain\Assistant\Script\ScriptSlot;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\MembershipState;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use App\Domain\Rooms\Channels\Storefront\QuickReplies\OfferedTimeReplies;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;

/*
 * Časy z nabídky Báry jako tlačítka ve výloze (#1815, ADR 0049 zásada 8): tabulka chování z ticketu řádek po řádku.
 * Časy jsou ze strukturovaných tvrzení zprávy, jen u poslední zprávy, po které zákazník nepsal.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    config(['services.gateway.storefront_url' => 'http://localhost:8080']);
    $this->withCredentials();
    Queue::fake();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-10 12:00', 'Europe/Prague'));
});

afterEach(fn () => CarbonImmutable::setTestNow());

/**
 * Zákazník výlohy napíše; vrátí cookies relace a zprávu.
 *
 * @param  array<string, string>  $cookies
 * @return array{array<string, string>, RoomMessage}
 */
function offerCustomerWrites(TestCase $test, Company $company, string $body, array $cookies = []): array
{
    $url = '/'.$company->slug;
    $page = $test->withUnencryptedCookies($cookies)->call('GET', $url)->assertOk();
    $cookies = $cookies === [] ? offerCookies($page, $cookies) : $cookies;
    preg_match('/name="_token" value="([^"]+)"/', $page->content(), $match);
    $sent = $test->withUnencryptedCookies($cookies)->post($url, ['_token' => $match[1], 'text' => $body])->assertStatus(303);
    $cookies = offerCookies($sent, $cookies);
    $test->withUnencryptedCookies($cookies);
    $input = CompanyContext::run($company->id, fn () => RoomMessage::query()->where('body', $body)->sole());

    return [$cookies, $input];
}

/**
 * @param  array<string, string>  $cookies
 * @return array<string, string>
 */
function offerCookies(TestResponse $response, array $cookies): array
{
    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() <= now()->getTimestamp()) {
            unset($cookies[$cookie->getName()]);

            continue;
        }
        $cookies[$cookie->getName()] = (string) $cookie->getValue();
    }

    return $cookies;
}

/** Firma s jedním aktivním členem: ten je řemeslník tahu. */
function offerCompany(string $name): Company
{
    $company = Companies::create($name);
    Companies::addMember($company, Companies::user());

    return $company;
}

/** Jediný aktivní člen firmy je řemeslník tahu, podle kterého se podepisují id oken a časů. */
function offerWorker(Company $company): string
{
    return CompanyContext::run($company->id, fn () => (string) Membership::query()->where('state', MembershipState::Active->value)->value('user_id'));
}

function offerWindow(Company $company, string $from, string $to, ?string $worker = null): FreeWindow
{
    $range = new TimeRange(CarbonImmutable::parse($from, 'Europe/Prague'), CarbonImmutable::parse($to, 'Europe/Prague'));

    return new FreeWindow($company->id, $worker ?? offerWorker($company), AppointmentKind::Survey, $range, 60);
}

/**
 * Odpověď Báry s tvrzeními, odeslaná do výlohy.
 *
 * @param  list<array<string, mixed>>  $claims
 */
function offerReply(Company $company, RoomMessage $input, array $claims, string $text = 'Mohu v těchto časech.'): RoomMessage
{
    $result = app(CustomerOutbox::class)->send(Actor::assistant($company->id), $input->room_id, new CheckedReply($text, $claims), InitiatedBy::Reply, null, 'offer:'.Str::uuid7(), $input->id);
    $message = Outbound::queued($company, $result);
    app(Dispatcher::class)->dispatchQueued($company->id, $message->id);

    return $message;
}

/**
 * Celý rozhovor relace výlohy: odpovědi i zákazníkovy zprávy v pořadí logu.
 *
 * @return list<array<string, mixed>>
 */
function offerConversation(TestCase $test, Company $company, string $after = '0:0'): array
{
    return $test->getJson("/api/storefront/{$company->slug}/live?after={$after}")->assertOk()->json('messages');
}

/**
 * Jen odpovědi Báry, bez zákazníkových zpráv (ty hlídají testy rozhovoru níž).
 *
 * @return list<array<string, mixed>>
 */
function offerMessages(TestCase $test, Company $company): array
{
    return array_values(array_filter(offerConversation($test, $company), fn (array $message): bool => $message['author']['kind'] !== 'customer'));
}

/** @return array<string, mixed> */
function offerStarts(FreeWindow $window, string ...$starts): array
{
    return ['kind' => 'free_window', 'window_id' => $window->id, 'starts_at' => array_values($starts)];
}

it('tři časy z nabídky přijdou jako tři tlačítka od nejbližšího času', function () {
    $company = offerCompany('Výloha');
    [, $input] = offerCustomerWrites($this, $company, 'Kdy můžete?');
    $window = offerWindow($company, '2026-11-11 08:00', '2026-11-12 16:00');

    offerReply($company, $input, [offerStarts($window, '2026-11-12T09:00:00+01:00', '2026-11-11T12:00:00+01:00', '2026-11-11T10:00:00+01:00')]);

    $messages = offerMessages($this, $company);
    expect($messages)->toHaveCount(1)
        ->and($messages[0]['quick_replies'])->toBe(['Ve středu 11. listopadu v 10:00', 'Ve středu 11. listopadu ve 12:00', 'Ve čtvrtek 12. listopadu v 9:00']);
});

it('časy z nabídky jako volné časy zaměření (tvrzení slot) jsou tlačítka a stejný čas se neopakuje', function () {
    $company = offerCompany('Výloha');
    [, $input] = offerCustomerWrites($this, $company, 'Kdy můžete?');
    $worker = offerWorker($company);
    $slot = fn (string $at): string => new ScriptSlot($company->id, $worker, new TimeRange(CarbonImmutable::parse($at, 'Europe/Prague'), CarbonImmutable::parse($at, 'Europe/Prague')->addHour()), Timezone::fromName('Europe/Prague'))->id;
    $window = offerWindow($company, '2026-11-11 08:00', '2026-11-11 16:00');

    offerReply($company, $input, [
        ['kind' => 'slot', 'slot_id' => $slot('2026-11-11 10:00')],
        ['kind' => 'slot', 'slot_id' => $slot('2026-11-11 14:00')],
        offerStarts($window, '2026-11-11T10:00:00+01:00'),
    ]);

    expect(offerMessages($this, $company)[0]['quick_replies'])->toBe(['Ve středu 11. listopadu v 10:00', 'Ve středu 11. listopadu ve 14:00']);
});

it('víc než čtyři časy dá jen první čtyři', function () {
    $company = offerCompany('Výloha');
    [, $input] = offerCustomerWrites($this, $company, 'Kdy můžete?');
    $window = offerWindow($company, '2026-11-11 08:00', '2026-11-11 18:00');

    offerReply($company, $input, [offerStarts($window, ...array_map(fn (int $hour): string => sprintf('2026-11-11T%02d:00:00+01:00', $hour), [8, 9, 10, 11, 12, 13]))]);

    expect(offerMessages($this, $company)[0]['quick_replies'])->toHaveCount(4)->and(offerMessages($this, $company)[0]['quick_replies'][3])->toBe('Ve středu 11. listopadu v 11:00');
});

it('celé okno bez vyjmenovaných časů tlačítka nemá', function () {
    $company = offerCompany('Výloha');
    [, $input] = offerCustomerWrites($this, $company, 'Kdy můžete?');

    offerReply($company, $input, [offerStarts(offerWindow($company, '2026-11-11 08:00', '2026-11-11 16:00'))]);

    $messages = offerMessages($this, $company);
    expect($messages)->toHaveCount(1)->and($messages[0])->not->toHaveKey('quick_replies');
});

it('zpráva bez tvrzení o časech tlačítka nemá', function () {
    $company = offerCompany('Výloha');
    [, $input] = offerCustomerWrites($this, $company, 'Dobrý den');

    offerReply($company, $input, [], 'Dobrý den, jak mohu pomoci?');

    expect(offerMessages($this, $company)[0])->not->toHaveKey('quick_replies');
});

it('další zpráva Báry shodí tlačítka u starší nabídky', function () {
    $company = offerCompany('Výloha');
    [, $input] = offerCustomerWrites($this, $company, 'Kdy můžete?');
    $window = offerWindow($company, '2026-11-11 08:00', '2026-11-11 16:00');
    $first = offerReply($company, $input, [offerStarts($window, '2026-11-11T10:00:00+01:00')]);
    $second = offerReply($company, $input, [offerStarts($window, '2026-11-11T12:00:00+01:00')], 'Spíš v poledne.');

    $messages = array_column(offerMessages($this, $company), null, 'id');

    expect($messages[$first->id])->not->toHaveKey('quick_replies')
        ->and($messages[$second->id]['quick_replies'])->toBe(['Ve středu 11. listopadu ve 12:00']);
});

it('ťuknutí je zpráva zákazníka s textem tlačítka a nabídka po ní zmizí', function () {
    $company = offerCompany('Výloha');
    [$cookies, $input] = offerCustomerWrites($this, $company, 'Kdy můžete?');
    $window = offerWindow($company, '2026-11-11 08:00', '2026-11-11 16:00');
    offerReply($company, $input, [offerStarts($window, '2026-11-11T10:00:00+01:00', '2026-11-11T12:00:00+01:00')]);
    $tap = offerMessages($this, $company)[0]['quick_replies'][1];

    [, $tapped] = offerCustomerWrites($this, $company, $tap, $cookies);

    expect($tapped->body)->toBe('Ve středu 11. listopadu ve 12:00')->and($tapped->direction->value)->toBe('inbound')
        ->and(offerMessages($this, $company)[0])->not->toHaveKey('quick_replies');
});

it('cizí, poškozené a neznámé id nic nenabídne a výloha neodpoví chybou', function () {
    $company = offerCompany('Výloha');
    $other = offerCompany('Jiná firma');
    [, $input] = offerCustomerWrites($this, $company, 'Kdy můžete?');
    $foreign = offerWindow($other, '2026-11-11 08:00', '2026-11-11 16:00');

    offerReply($company, $input, [
        offerStarts($foreign, '2026-11-11T10:00:00+01:00'),
        ['kind' => 'slot', 'slot_id' => 'survey:nesmysl'],
        ['kind' => 'slot', 'slot_id' => 42],
        ['kind' => 'free_window', 'window_id' => null, 'starts_at' => 'špatně'],
        offerStarts(offerWindow($company, '2026-11-11 08:00', '2026-11-11 16:00'), 'včera', '2026-11-20T10:00:00+01:00'),
        ['kind' => 'neznamy_druh'],
    ]);

    expect(offerMessages($this, $company)[0])->not->toHaveKey('quick_replies');
});

it('zpráva jiného kanálu než výloha tlačítka nedostane', function () {
    $company = offerCompany('Výloha');
    $customer = Outbound::customer($company, 'sms');
    $window = offerWindow($company, '2026-11-11 08:00', '2026-11-11 16:00');
    $input = Outbound::message($company, $customer['input']);
    $reply = offerReply($company, $input, [offerStarts($window, '2026-11-11T10:00:00+01:00')]);

    $offers = CompanyContext::run($company->id, fn () => app(OfferedTimeReplies::class)->for($reply->room_id, [RoomMessage::query()->findOrFail($reply->id)]));

    expect($reply->channel)->toBe('sms')->and($offers)->toBe([]);
});

it('uplynulý čas tlačítko nemá, budoucí ve stejné zprávě zůstane, a když nezbude žádný, zpráva tlačítka nemá', function () {
    $company = offerCompany('Výloha');
    [, $input] = offerCustomerWrites($this, $company, 'Kdy můžete?');
    $window = offerWindow($company, '2026-11-09 08:00', '2026-11-11 16:00');

    offerReply($company, $input, [offerStarts($window, '2026-11-09T10:00:00+01:00', '2026-11-11T10:00:00+01:00')]);
    expect(offerMessages($this, $company)[0]['quick_replies'])->toBe(['Ve středu 11. listopadu v 10:00']);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-12 08:00', 'Europe/Prague'));
    expect(offerMessages($this, $company)[0])->not->toHaveKey('quick_replies');
});

it('nejdelší možný text tlačítka se vejde do limitu rychlé odpovědi', function () {
    $zone = Timezone::fromName('Europe/Prague');
    $longest = collect(range(0, 6))->map(fn (int $day) => CarbonImmutable::parse('2026-11-23 12:00', 'Europe/Prague')->addDays($day))
        ->map(fn (CarbonImmutable $at): string => OfferedTimeReplies::text($at, $zone))->sortByDesc(fn (string $text): int => mb_strlen($text))->first();

    expect($longest)->toBe('Ve čtvrtek 26. listopadu ve 12:00')->and(mb_strlen($longest))->toBeLessThanOrEqual(QuickReplies::MAX_LENGTH);
});

it('firma s víc aktivními členy tlačítka nenabídne a výloha neodpoví chybou', function () {
    $company = offerCompany('Výloha');
    [, $input] = offerCustomerWrites($this, $company, 'Kdy můžete?');
    $window = offerWindow($company, '2026-11-11 08:00', '2026-11-11 16:00');
    Companies::addMember($company, Companies::user());

    offerReply($company, $input, [offerStarts($window, '2026-11-11T10:00:00+01:00')]);

    expect(offerMessages($this, $company)[0])->not->toHaveKey('quick_replies');
});

it('rozhovor má zákazníkovy zprávy (psané i ťuknuté) i odpovědi Báry v pořadí a se rozlišeným autorem', function () {
    $company = offerCompany('Výloha');
    [$cookies, $input] = offerCustomerWrites($this, $company, 'Kdy můžete?');
    $window = offerWindow($company, '2026-11-11 08:00', '2026-11-11 16:00');
    offerReply($company, $input, [offerStarts($window, '2026-11-11T10:00:00+01:00')]);
    $tap = offerMessages($this, $company)[0]['quick_replies'][0];
    offerCustomerWrites($this, $company, $tap, $cookies);

    $conversation = offerConversation($this, $company);

    expect(array_map(fn (array $message): string => $message['author']['kind'], $conversation))->toBe(['customer', 'assistant', 'customer'])
        ->and([$conversation[0]['text'], $conversation[2]['text']])->toBe(['Kdy můžete?', 'Ve středu 11. listopadu v 10:00'])
        ->and($conversation[1]['text'])->toEndWith('Mohu v těchto časech.')
        ->and($conversation[0]['author']['name'])->toBe('')
        ->and($conversation[1])->not->toHaveKey('quick_replies');
});

it('kurzor `after` platí pro oba směry: po zprávě zákazníka přijdou jen novější zprávy', function () {
    $company = offerCompany('Výloha');
    [$cookies, $input] = offerCustomerWrites($this, $company, 'Kdy můžete?');
    $first = offerConversation($this, $company);
    offerReply($company, $input, [], 'Dobrý den.');
    $second = offerConversation($this, $company, $first[0]['cursor']);
    offerCustomerWrites($this, $company, 'Díky', $cookies);
    $third = offerConversation($this, $company, $second[0]['cursor']);

    expect(array_column($first, 'text'))->toBe(['Kdy můžete?'])
        ->and($second)->toHaveCount(1)->and($second[0]['text'])->toEndWith('Dobrý den.')
        ->and(array_column($third, 'text'))->toBe(['Díky']);
});

it('cizí relace, místnost ani firma zákazníkovy zprávy nevidí', function () {
    $company = offerCompany('Výloha');
    $other = offerCompany('Jiná firma');
    [$mine] = offerCustomerWrites($this, $company, 'Moje zpráva');
    [$cookies] = offerCustomerWrites($this, $company, 'Zpráva souseda');
    offerCustomerWrites($this, $other, 'Zpráva v jiné firmě');

    expect(array_column(offerConversation($this->withUnencryptedCookies($cookies), $company), 'text'))->toBe(['Zpráva souseda']);
    expect(array_column(offerConversation($this->withUnencryptedCookies($mine), $company), 'text'))->toBe(['Moje zpráva']);
});
