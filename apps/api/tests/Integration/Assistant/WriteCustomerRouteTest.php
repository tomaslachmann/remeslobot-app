<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Company\Company;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\RecordIdentifierComplaint;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Actions\SetPreferredChannel;
use App\Domain\People\Identifiers\IdentifierFingerprint;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\Commands\CustomerReply\ReplyRoute;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\Email\EmailTransport;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\ReachableChannels;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Kontakt na kartě `write_customer` je adresa, na kterou zpráva po schválení opravdu odejde (#2064, review #2172 kolo 2 S1):
 * karta ji bere z téže trasy jako odeslání, ne z vlastního hledání. SMS i e-mail jdou skutečným odesláním kanálu přes
 * falešný ovladač, takže test porovná větu karty s adresou, kterou dostal poskytovatel.
 *
 * | Jana Nováková | Kontakt na kartě = adresa odeslání |
 * |---|---|
 * | píše SMS, přání nemá | číslo |
 * | píše SMS, přeje si e-mail | e-mail, ne starší číslo |
 * | poslední SMS z druhého čísla | druhé číslo |
 * | ještě nenapsala (bez místnosti), přání nemá / přeje si e-mail | číslo / e-mail |
 * | „pošli jí to e-mailem“, psala z druhé adresy | druhá adresa |
 * | přeje si e-mail, na starší adresu si stěžovala | novější adresa |
 * | přeje si e-mail, novou adresu uvedla sama (#1996) | nová adresa |
 * | píše z výlohy (kanál bez adresy) | jen jméno, žádné číslo |
 * | do její místnosti psala naposledy kontaktní osoba Eva | jméno i číslo Jany (#137), stejně pole `recipient` a výsledek pro Báru |
 * | po vzniku karty napsala z druhého čísla | věta zůstane (platí ke vzniku karty), `recipient` i odeslání mají druhé číslo |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::install();
    // Skutečné odeslání e-mailu místo testovacího poskytovatele: vybírá adresu stejně jako v provozu.
    app()->bind(EmailTransport::class, fn (Application $app) => $app->build(EmailTransport::class));
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    WriteCustomerScene::asks($this->scene);
    WriteCustomerScene::drain();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

const WCROUTE_PHONE = '+420777555444';
const WCROUTE_SECOND_PHONE = '+420602555666';
const WCROUTE_EMAIL = 'jana.novakova@example.cz';
const WCROUTE_SECOND_EMAIL = 'jana.nova@example.cz';

/**
 * Jana Nováková s kontakty `$contacts` (druh, hodnota) v pořadí zápisu; `$wish` je kanál, který si přeje. Vrátí její ID.
 *
 * @param  list<array{string, string}>  $contacts
 */
function wcrouteJana(Company $company, array $contacts, ?string $wish = null): string
{
    $identifiers = array_map(fn (array $contact) => ['type' => $contact[0], 'value' => $contact[1]], $contacts);
    $jana = (string) People::run($company, new CreatePerson('Jana Nováková', roles: [PersonRole::Customer], identifiers: $identifiers))->data['person_id'];
    // Pořadí stáří kontaktů napevno: hodiny databáze stojí, při shodě času by „nejstarší“ rozhodlo náhodné ID.
    foreach ($contacts as $age => [, $value]) {
        DB::connection(Connections::OWNER)->table('person_identifiers')->where('person_id', $jana)->where('value_normalized', $value)->update(['created_at' => now()->subDays(10 - $age)]);
    }
    if ($wish !== null) {
        People::run($company, new SetPreferredChannel($jana, $wish));
    }

    return $jana;
}

/** Jana napíše e-mail z adresy `$address`; vrátí místnost. */
function wcrouteEmail(Company $company, string $address): string
{
    return (string) Rooms::receive($company, new IncomingMessage('email', 'ses', (string) Str::uuid7(), 'Kdy dorazíte?', senderAddress: $address))->roomId;
}

/** Adresy všech dosud odeslaných SMS a e-mailů. @return list<string> */
function wcrouteAddresses(): array
{
    return [...array_column(Outbound::sms(), 'phone'), ...array_map(fn (EmailMessage $message) => $message->to, app(FakeEmailSender::class)->sent())];
}

/**
 * Řemeslník řekne, ať Bára Janě napíše; `$channel` je kanál z jeho věty. Komu Bára tím kanálem ještě nepsala, u toho první
 * volání vrátí větu o představení (`$opening`) a ke kontrole jde až druhé. Vrátí ID karty a její větu.
 *
 * @return array{string, string}
 */
function wcrouteCard(Appointments $scene, ?string $channel, bool $opening): array
{
    $write = fn (string $id) => WriteCustomerScene::write($scene, ['name' => 'Jana Nováková', 'text' => 'Pan Hájek dnes přijde později.', 'channel' => $channel], $id);
    TradesmanTurns::ask($scene, 'Napiš Novákové, že přijdu později.', [...($opening ? [$write('call_opening')] : []), $write('call_write'), ReplyTurns::checkPasses(), Reply::withText('Mám to nachystané.')]);
    WriteCustomerScene::drain();
    [$card] = array_values(array_filter(WriteCustomerScene::cards($scene), fn (array $card) => $card['type'] === 'approval'));

    return [(string) $card['id'], WriteCustomerScene::cardText($card)];
}

/** Řemeslník kartu schválí a dispečer zprávu odešle; vrátí adresy, na které tím něco odešlo. @return list<string> */
function wcrouteApprove(Appointments $scene, string $card): array
{
    $before = wcrouteAddresses();
    Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => 'approve']);
    WriteCustomerScene::drain();
    Outbound::dispatch(now('Europe/Prague')->addMinutes(5)->format('Y-m-d H:i'));
    $after = wcrouteAddresses();
    foreach ($before as $address) {
        unset($after[array_search($address, $after, true)]);
    }

    return array_values($after);
}

it('karta ukáže přesně adresu, na kterou zpráva po schválení odejde', function (Closure $prepare, string $shown, string $address, ?string $channel = null, bool $opening = false) {
    $room = $prepare($this->scene->company);
    if ($room !== null) {
        WriteCustomerScene::greeted($this->scene, $room);
    }
    WriteCustomerScene::drain();

    [$card, $text] = wcrouteCard($this->scene, $channel, $opening);

    expect($text)->toBe("Komu: Jana Nováková, {$shown}. Napsala bych takhle. Můžu to poslat?".WriteCustomerScene::ASKED)
        ->and(wcrouteApprove($this->scene, $card))->toBe([$address]);
})->with([
    'píše SMS, přání nemá' => [function (Company $company): string {
        wcrouteJana($company, [['email', WCROUTE_EMAIL], ['phone', WCROUTE_PHONE]]);

        return (string) Rooms::sms($company, WCROUTE_PHONE, 'Kdy dorazíte?')->roomId;
    }, '+420 777 555 444', WCROUTE_PHONE],
    'píše SMS, přeje si e-mail' => [function (Company $company): string {
        wcrouteJana($company, [['phone', WCROUTE_PHONE], ['email', WCROUTE_EMAIL]], 'email');

        return (string) Rooms::sms($company, WCROUTE_PHONE, 'Kdy dorazíte?')->roomId;
    }, WCROUTE_EMAIL, WCROUTE_EMAIL],
    'poslední SMS z druhého čísla' => [function (Company $company): string {
        wcrouteJana($company, [['phone', WCROUTE_PHONE], ['phone', WCROUTE_SECOND_PHONE]]);
        Rooms::sms($company, WCROUTE_PHONE, 'Kdy dorazíte?');

        return (string) Rooms::sms($company, WCROUTE_SECOND_PHONE, 'Píšu z druhého čísla.')->roomId;
    }, '+420 602 555 666', WCROUTE_SECOND_PHONE],
    'bez místnosti, přání nemá' => [function (Company $company): null {
        wcrouteJana($company, [['phone', WCROUTE_PHONE]]);

        return null;
    }, '+420 777 555 444', WCROUTE_PHONE, null, true],
    'bez místnosti, přeje si e-mail' => [function (Company $company): null {
        wcrouteJana($company, [['phone', WCROUTE_PHONE], ['email', WCROUTE_EMAIL]], 'email');

        return null;
    }, WCROUTE_EMAIL, WCROUTE_EMAIL, null, true],
    'kanál z věty řemeslníka, psala z druhé adresy' => [function (Company $company): string {
        wcrouteJana($company, [['phone', WCROUTE_PHONE], ['email', WCROUTE_EMAIL], ['email', WCROUTE_SECOND_EMAIL]]);

        return wcrouteEmail($company, WCROUTE_SECOND_EMAIL);
    }, WCROUTE_SECOND_EMAIL.', e-mailem', WCROUTE_SECOND_EMAIL, 'email'],
    'přeje si e-mail, na starší adresu si stěžovala' => [function (Company $company): string {
        wcrouteJana($company, [['email', WCROUTE_EMAIL], ['email', WCROUTE_SECOND_EMAIL], ['phone', WCROUTE_PHONE]], 'email');
        People::run($company, new RecordIdentifierComplaint(IdentifierFingerprint::of($company->id, 'email', WCROUTE_EMAIL)));

        return (string) Rooms::sms($company, WCROUTE_PHONE, 'Kdy dorazíte?')->roomId;
    }, WCROUTE_SECOND_EMAIL, WCROUTE_SECOND_EMAIL],
    'přeje si e-mail, novou adresu uvedla sama (#1996)' => [function (Company $company): string {
        $jana = wcrouteJana($company, [['phone', WCROUTE_PHONE], ['email', WCROUTE_EMAIL]], 'email');
        $room = (string) Rooms::sms($company, WCROUTE_PHONE, 'Pište mi na jana.nova@example.cz.')->roomId;
        $from = CompanyContext::run($company->id, fn () => (string) DB::table('person_identifiers')->where('value_normalized', WCROUTE_PHONE)->value('id'));
        People::run($company, new RecordUnverifiedContact($jana, null, ['email' => WCROUTE_SECOND_EMAIL], $from));

        return $room;
    }, WCROUTE_SECOND_EMAIL, WCROUTE_SECOND_EMAIL],
]);

it('výloha adresu nemá: karta ukáže jen jméno, ne číslo, na které zpráva nejde, a po schválení nikam jinam neodejde', function () {
    $jana = wcrouteJana($this->scene->company, [['phone', WCROUTE_PHONE]]);
    $room = (string) Rooms::receive($this->scene->company, new IncomingMessage('storefront', 'storefront', (string) Str::uuid7(), 'Kdy dorazíte?', senderPersonId: $jana))->roomId;
    WriteCustomerScene::greeted($this->scene, $room);
    WriteCustomerScene::drain();

    [$card, $text] = wcrouteCard($this->scene, null, false);

    expect($text)->toBe('Komu: Jana Nováková. Napsala bych takhle. Můžu to poslat?'.WriteCustomerScene::ASKED)
        ->and(wcrouteApprove($this->scene, $card))->toBe([])
        ->and(array_column(Turns::outbound($this->scene->company, $room), 'channel'))->each->toBe('storefront');
});

/** Kudy a komu karta `$card` podle dnešního stavu odejde, jak to ukáže aplikace (`recipient`, #788). @return array<string, mixed>|null */
function wcrouteRecipient(Appointments $scene, string $card): ?array
{
    return CompanyContext::run($scene->company->id, function () use ($scene, $card): ?array {
        $proposal = Proposals::load($scene->company, $card);
        $route = app(ReplyRoute::class)->chosen($proposal->payload['command']['input'], $proposal->company_id, $proposal->subject_id, $proposal->turn_id, partOfConversation: false);
        $person = $route?->recipient()->personId;

        return $route === null ? null : ['person' => $person === null ? null : Person::query()->findOrFail($person)->display_name, 'address' => app(ReachableChannels::class)->addressIn(app(Channels::class)->get($route->channel), $route->recipient())['address'] ?? null];
    });
}

it('do místnosti Jany psala naposledy kontaktní osoba Eva: karta, `recipient` i výsledek pro Báru říkají Janu a zpráva jde jí (#137)', function () {
    $jana = wcrouteJana($this->scene->company, [['phone', WCROUTE_PHONE]]);
    People::create($this->scene->company, 'Eva Nováková', WCROUTE_SECOND_PHONE);
    $room = (string) Rooms::sms($this->scene->company, WCROUTE_PHONE, 'Kdy dorazíte?')->roomId;
    WriteCustomerScene::greeted($this->scene, $room);
    expect((string) Rooms::sms($this->scene->company, WCROUTE_SECOND_PHONE, 'Tady Eva, řeším to za Janu.', roomPersonId: $jana)->roomId)->toBe($room);
    WriteCustomerScene::drain();

    $model = TradesmanTurns::ask($this->scene, 'Napiš Novákové, že přijdu později.', [WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => 'Pan Hájek dnes přijde později.']), ReplyTurns::checkPasses(), Reply::withText('Mám to nachystané.')]);
    WriteCustomerScene::drain();
    [$card] = array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'));

    expect(WriteCustomerScene::cardText($card))->toBe('Komu: Jana Nováková, +420 777 555 444. Napsala bych takhle. Můžu to poslat?'.WriteCustomerScene::ASKED)
        ->and(ReplyTurns::results($model)[0])->toBe([CustomerCard::PENDING.CustomerCard::recipientNamed('Jana Nováková'), false])
        ->and(wcrouteRecipient($this->scene, (string) $card['id']))->toBe(['person' => 'Jana Nováková', 'address' => WCROUTE_PHONE])
        ->and(wcrouteApprove($this->scene, (string) $card['id']))->toBe([WCROUTE_PHONE]);
});

it('Jana po vzniku karty napíše z druhého čísla: věta karty zůstane, `recipient` i odeslání mají druhé číslo', function () {
    wcrouteJana($this->scene->company, [['phone', WCROUTE_PHONE], ['phone', WCROUTE_SECOND_PHONE]]);
    $room = (string) Rooms::sms($this->scene->company, WCROUTE_PHONE, 'Kdy dorazíte?')->roomId;
    WriteCustomerScene::greeted($this->scene, $room);
    WriteCustomerScene::drain();
    [$card, $text] = wcrouteCard($this->scene, null, false);

    Rooms::sms($this->scene->company, WCROUTE_SECOND_PHONE, 'Píšu z druhého čísla.');
    WriteCustomerScene::drain();
    [$same] = array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $row) => $row['id'] === $card));

    expect($text)->toBe('Komu: Jana Nováková, +420 777 555 444. Napsala bych takhle. Můžu to poslat?'.WriteCustomerScene::ASKED)
        ->and(WriteCustomerScene::cardText($same))->toBe($text)
        ->and(wcrouteRecipient($this->scene, $card))->toBe(['person' => 'Jana Nováková', 'address' => WCROUTE_SECOND_PHONE])
        ->and(wcrouteApprove($this->scene, $card))->toBe([WCROUTE_SECOND_PHONE]);
});
