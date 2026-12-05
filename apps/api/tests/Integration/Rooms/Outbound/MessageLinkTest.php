<?php

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\CustomerPortal\Messages\DerivedLinkTokens;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\LinkMessages;
use Tests\Support\Outbound\PortalLinkTemplate;
use Tests\Support\Proposals;

/*
 * Odkaz do portálu ve zprávě bez tokenu v uložených datech (#277, #1530, dodatek ADR 0047). Zpráva nese druh a záznam
 * odkazu (`link_kind`, `link_ref`) a text jen zástupné místo; adresu s tokenem odvozeným z ID odkazu složí až odeslání
 * kanálem a výloha zákazníka. Šev: hranice odchozích zpráv a dispečer s fake SMS.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zpráva s odkazem kanálem SMS | řádek nese zástupné místo a odkaz; SMS dostane adresu na jeho místě (délka SMS se počítá s ní) a adresa portál otevře |
 * | celá cesta, výloha, mobil, tah modelu | `MessageLinkLeakTest` |
 * | mrtvý nebo cizí odkaz, výměna klíče, chyba šablony | `MessageLinkCheckTest` |
 * | zástupné místo ve zprávě bez odkazu (napsal ho model nebo zákazník) | nerozvine se: rozvíjí se jen podle odkazu v řádku |
 * | šablona s odkazem bez odkazu, odkaz jiného druhu, šablona bez odkazu s odkazem | chyba v kódu |
 * | vydání pod týmž klíčem znovu | týž odkaz, druhý nevznikne; odmítnutí se zopakuje jako odmítnutí, ne konflikt klíče |
 * | vlastní klíč `PORTAL_LINK_KEY` | token jiný než z APP_KEY; krátký klíč (i předchozí) je chyba |
 * | výroba bez `PORTAL_LINK_KEY` | kontrola při startu selže; při vývoji se klíč odvodí z APP_KEY |
 * | náhodný odkaz z `PortalLinks::issue()` | platí dál (`PortalLinkTest`) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    app()->tag([PortalLinkTemplate::class], RoomsServiceProvider::TEMPLATES);
    Queue::fake([FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-03 10:00');
});
afterEach(fn () => Outbound::resetClock());

it('zpráva s odkazem nese v řádku jen zástupné místo; SMS dostane adresu, která portál otevře', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company, 'sms');

    $queued = LinkMessages::send($company, $customer['room'], $customer['person'], 'sms');
    Outbound::dispatch('2026-11-03 10:02');
    $sent = Outbound::message($company, $queued->id);
    $sms = Outbound::sms()[0]['text'] ?? '';
    $token = LinkMessages::token($sms);

    expect([$queued->body, $queued->link_kind, $queued->link_ref])->toBe(['Fakturu najdete tady: [odkaz do portálu]', 'portal', CompanyContext::run($company->id, fn () => DB::table('portal_links')->value('id'))])
        ->and($sent->body)->toEndWith(PortalMessageLink::PLACEHOLDER)
        // SMS je uložený text (s oznámením AI) s adresou místo zástupného místa: délku SMS počítá poskytovatel z ní.
        ->and($sms)->toBe(str_replace(PortalMessageLink::PLACEHOLDER, route('portal.show', ['token' => $token]), $sent->body))
        ->and(app(PortalLinks::class)->open($token)?->id)->toBe($queued->link_ref);
});

it('zástupné místo ve zprávě bez odkazu v řádku se nerozvine', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company, 'sms');
    Outbound::send($company, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']);
    $plain = Outbound::outgoing($company, $customer['room'])[0];
    // Zástupné místo, které by napsal model nebo zákazník: řádek odkaz nenese.
    $plain->body = 'Tady: '.PortalMessageLink::PLACEHOLDER;

    expect(CompanyContext::run($company->id, fn () => app(MessageLinks::class)->expand($plain)))->toBe('Tady: [odkaz do portálu]');
});

it('šablona s odkazem jde vykreslit jen s odkazem svého druhu', function (string $case) {
    $other = new MessageLinkRef('other', (string) Str::uuid7());
    $portal = new MessageLinkRef(PortalMessageLink::NAME, (string) Str::uuid7());
    $render = match ($case) {
        'bez odkazu' => fn () => app(MessageTemplates::class)->render(PortalLinkTemplate::NAME),
        'odkaz jiného druhu' => fn () => app(MessageTemplates::class)->renderLinked(PortalLinkTemplate::NAME, $other),
        'šablona bez odkazu s odkazem' => fn () => new MessageTemplates([new HandoffTemplate])->renderLinked(HandoffTemplate::NAME, $portal),
    };

    expect($render)->toThrow(LogicException::class);
})->with(['bez odkazu', 'odkaz jiného druhu', 'šablona bez odkazu s odkazem']);

it('vydání odkazu pod týmž klíčem vrátí týž odkaz, i po odmítnutí', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company, 'sms');
    $stranger = Outbound::customer($company, 'sms', '+420731000222');
    $job = Jobs::create($company, $customer['person']);
    $actor = Outbound::tradesman($company);
    $issue = fn (string $person, string $key) => app(PortalLinks::class)->issueLinked($actor, $job, $person, $key);

    $first = $issue($customer['person'], 'test:link');
    // Odmítnutí (člověk mimo zakázku) se pod týmž klíčem zopakuje jako odmítnutí, ne konflikt klíče s novým ID odkazu.
    $rejected = fn () => $issue($stranger['person'], 'test:rejected');

    expect($issue($customer['person'], 'test:link'))->toBe($first)
        ->and(CompanyContext::run($company->id, fn () => DB::table('portal_links')->count()))->toBe(1)
        ->and($rejected)->toThrow(Rejection::class)
        ->and($rejected)->toThrow(Rejection::class);
});

it('vlastní klíč odkazů dá jiný token než klíč z APP_KEY; krátký klíč je chyba', function () {
    $id = (string) Str::uuid7();
    $derived = DerivedLinkTokens::current($id);

    config()->set('portal.link_key', str_repeat('k', 32));
    $own = DerivedLinkTokens::current($id);
    config()->set('portal.previous_link_keys', 'kratky');

    expect($own)->not->toBe($derived)->toHaveLength(43)
        ->and(fn () => DerivedLinkTokens::of($id))->toThrow(LogicException::class);
});

it('ve výrobě je vlastní klíč odkazů povinný, vazba na APP_KEY je jen pro vývoj', function () {
    config()->set('portal.link_key', null);
    $id = (string) Str::uuid7();

    expect(DerivedLinkTokens::current($id))->toHaveLength(43)
        ->and(fn () => DerivedLinkTokens::assertConfigured())->toThrow(LogicException::class, 'PORTAL_LINK_KEY');

    config()->set('portal.link_key', str_repeat('k', 32));
    DerivedLinkTokens::assertConfigured();
});
