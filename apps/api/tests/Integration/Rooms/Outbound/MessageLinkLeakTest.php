<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Channels\Storefront\StorefrontMessages;
use App\Domain\Rooms\Channels\Storefront\StorefrontReplies;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\Connections;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\LinkMessages;
use Tests\Support\Outbound\PortalLinkTemplate;
use Tests\Support\Proposals;

/*
 * Kam adresa odkazu do portálu ze zprávy nedojde (#277, dodatek ADR 0047). Celá cesta: zařazení, odeslání SMS
 * i výlohou, deník a konzumenti událostí, čtení výlohou, API mobilu a skutečný tah parťáka nad místností se zprávou
 * (falešný model). Fronta je databázová, takže v datech jsou i náklady jobů.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | celá cesta SMS i výlohou | token není v žádném sloupci databáze (všechna schémata; text, JSON, `bytea`, pole: záznam příkazu, události, deník, fronta jobů, `model_calls`, `assistant_tool_records`…) ani v logu; zástupné místo ano |
 * | výloha | zákazník relace dostane adresu, která portál otevře |
 * | API mobilu a tah modelu | jen zástupné místo |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    app()->tag([PortalLinkTemplate::class], RoomsServiceProvider::TEMPLATES);
    Queue::fake([FillAccountGender::class, FillAccountNameForms::class]);
    // Ostatní joby jdou do skutečné fronty v databázi: jejich náklad je ve skenu.
    config()->set('queue.default', 'database');
    Outbound::at('2026-11-03 10:00');
});
afterEach(function () {
    Outbound::resetClock();
    Turns::repairInserts();
});

it('token není v databázi, frontě ani logu po odeslání SMS i výlohou, čtení výlohou, mobilem a tahu parťáka', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$logged) {
        $logged[] = $log->message.' '.json_encode($log->context);
    });
    ['token' => $apiToken, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $sms = Outbound::customer($company, 'sms');
    $received = app(StorefrontMessages::class)->receive($company->id, 'relace-a', 'Pošlete mi fakturu.');
    $room = (string) $received->roomId;
    // První zprávu zákazníka už tah vyřídil: další tah vezme jen novou a zprávu s odkazem dostane v historii.
    Turns::finished($company, AssistantMode::Customer, $room, lastInputId: (string) $received->messageId);

    LinkMessages::send($company, $sms['room'], $sms['person'], 'sms');
    $message = LinkMessages::send($company, $room, (string) $received->senderPersonId, 'storefront');
    Outbound::dispatch('2026-11-03 10:02');
    app(Dispatcher::class)->dispatchQueued($company->id, $message->id);
    $storefront = app(StorefrontReplies::class)->since($company->id, 'relace-a', '0:0')['messages'];
    // Další zpráva zákazníka a skutečný tah parťáka nad ní.
    app(StorefrontMessages::class)->receive($company->id, 'relace-a', 'Děkuji, otevřu to.');
    $model = FakeModel::swap([Reply::withText('Ráda pomohu.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);
    app(EventConsumers::class)->run();
    $mobile = $this->withToken($apiToken)->getJson("/api/companies/{$company->id}/rooms/{$room}/messages")->assertOk()->json('messages');
    $tokens = [LinkMessages::token(implode(' ', array_column(Outbound::sms(), 'text'))), LinkMessages::token(array_column(array_filter($storefront, fn (array $reply) => $reply['author']['kind'] !== 'customer'), 'text')[0] ?? '')];
    $prompts = print_r($model->prompts(), true);

    // Kontroly, že sken vidí data firmy, model dostal historii a fronta něco nese (bez nich by prázdný výsledek nic neříkal).
    // Text zprávy bez diakritiky: sloupec `json` drží text, jak ho zapsal `json_encode` (s escapovanou diakritikou).
    expect(LinkMessages::storedIn('Fakturu najdete tady'))->toContain('public.room_messages.body')->toContain('public.model_calls.request')
        ->and(DB::connection(Connections::OWNER)->table('jobs')->count())->toBeGreaterThan(0)
        ->and($prompts)->toContain(PortalMessageLink::PLACEHOLDER)
        ->and(array_map(fn (string $token) => app(PortalLinks::class)->open($token)?->id, $tokens))->not->toContain(null)
        ->and(array_column($mobile, 'body'))->toContain(Outbound::message($company, $message->id)->body);
    foreach ($tokens as $token) {
        expect(LinkMessages::storedIn($token))->toBe([])
            ->and(array_filter($logged, fn (string $line) => str_contains($line, $token)))->toBe([])
            ->and($prompts)->not->toContain($token)
            ->and(json_encode($mobile))->not->toContain($token);
    }
});
