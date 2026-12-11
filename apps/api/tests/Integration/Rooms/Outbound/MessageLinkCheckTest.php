<?php

use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Rooms\Channels\Storefront\StorefrontMessages;
use App\Domain\Rooms\Channels\Storefront\StorefrontReplies;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\Links\UnavailableLink;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\LinkMessages;
use Tests\Support\Outbound\PortalLinkTemplate;
use Tests\Support\Proposals;

/*
 * Zákazník nedostane mrtvý ani cizí odkaz do portálu (#277, dodatek ADR 0047). Adresu skládá odeslání a výloha z odkazu
 * ve zprávě; modul odkazu ověří otisk tokenu proti uloženému (klíč z doby vydání), platnost odkazu, firmu a příjemce.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | výměna klíče, starý klíč v `PORTAL_LINK_PREVIOUS_KEYS` | zpráva zařazená před výměnou odejde s adresou, která portál otevře |
 * | výměna klíče bez předchozího klíče, odkaz odvolaný, odkaz jiného člověka, odkaz jiné firmy, zástupné místo chybí | odeslání `failed` s důvodem `link_unavailable` (ne `unknown`, žádné „Poslat znovu?“), SMS neodejde, chyba nahlášená |
 * | výloha po výměně klíče bez předchozího | zprávu s mrtvým odkazem vynechá a nahlásí, ostatní zprávy ukáže |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    app()->tag([PortalLinkTemplate::class], RoomsServiceProvider::TEMPLATES);
    Queue::fake([FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-03 10:00');
    config()->set('portal.link_key', str_repeat('a', 32));
});
afterEach(fn () => Outbound::resetClock());

it('zpráva zařazená před výměnou klíče odejde, když je starý klíč mezi předchozími', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company, 'sms');
    LinkMessages::send($company, $customer['room'], $customer['person'], 'sms');
    config()->set(['portal.link_key' => str_repeat('b', 32), 'portal.previous_link_keys' => str_repeat('a', 32)]);

    Outbound::dispatch('2026-11-03 10:02');
    $token = LinkMessages::token(Outbound::sms()[0]['text'] ?? '');

    expect(app(PortalLinks::class)->open($token))->not->toBeNull();
});

it('mrtvý nebo cizí odkaz neodejde: odeslání failed s důvodem, ne unknown', function (string $case) {
    Exceptions::fake();
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company, 'sms');
    $other = Outbound::customer($company, 'sms', '+420731000222');
    $foreign = Companies::create('Novák střechy');
    $link = match ($case) {
        'jiný člověk' => LinkMessages::issue($company, $other['person'], 'test:other'),
        'jiná firma' => LinkMessages::issue($foreign, Outbound::customer($foreign, 'sms')['person'], 'test:foreign'),
        default => null,
    };
    $message = LinkMessages::send($company, $customer['room'], $customer['person'], 'sms', $link);
    match ($case) {
        'výměna klíče' => config()->set('portal.link_key', str_repeat('b', 32)),
        'odvolaný' => expect(app(PortalLinks::class)->revoke(Outbound::tradesman($company), (string) $message->link_ref)->ok())->toBeTrue(),
        'bez zástupného místa' => DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['body' => 'Fakturu najdete u nás.']),
        default => null,
    };

    Outbound::dispatch('2026-11-03 10:02');
    $sent = Outbound::message($company, $message->id);

    expect([$sent->status, $sent->status_reason])->toBe([OutboundStatus::Failed, UnavailableLink::REASON])
        ->and(Outbound::sms())->toBe([]);
    Exceptions::assertReported(UnavailableLink::class);
})->with(['výměna klíče', 'odvolaný', 'jiný člověk', 'jiná firma', 'bez zástupného místa']);

it('výloha vynechá zprávu s mrtvým odkazem a nahlásí ji, ostatní ukáže', function () {
    Exceptions::fake();
    $company = Companies::create('Hájek podlahy');
    $received = app(StorefrontMessages::class)->receive($company->id, 'relace-a', 'Pošlete mi fakturu.');
    $room = (string) $received->roomId;
    $person = (string) $received->senderPersonId;
    $dead = LinkMessages::send($company, $room, $person, 'storefront');
    $live = LinkMessages::send($company, $room, $person, 'storefront', LinkMessages::issue($company, $person, 'test:live'));
    foreach ([$dead, $live] as $message) {
        app(Dispatcher::class)->dispatchQueued($company->id, $message->id);
    }
    // Odkaz první zprávy po odeslání odvolaný: výloha ho při dalším čtení nesloží.
    expect(app(PortalLinks::class)->revoke(Outbound::tradesman($company), (string) $dead->link_ref)->ok())->toBeTrue();

    // Výloha od #1871 ukazuje i vlastní zprávu zákazníka (první), pak živou zprávu s odkazem.
    $shown = app(StorefrontReplies::class)->since($company->id, 'relace-a', '0:0')['messages'];

    expect(array_column($shown, 'id'))->toBe([(string) $received->messageId, $live->id])
        ->and(app(PortalLinks::class)->open(LinkMessages::token($shown[1]['text'] ?? '')))->not->toBeNull();
    Exceptions::assertReported(UnavailableLink::class);
});
