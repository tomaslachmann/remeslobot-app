<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * „Mám dotaz“ k nabídce v portálu (#274, část D): dotaz jde jedinou cestou příchozích zpráv (`Inbox::receive`,
 * kanál `portal`) do místnosti autora a tah nad ním připraví návrh řemeslníkovi (#31; start tahu hlídá
 * `RoomTurnTriggerTest`). Odesílatel je jen z odkazu. Odpověď jde kanálem, kterým autor naposledy psal jinudy,
 * jinak SMS (rozhodnutí orchestrátora k review #1388); odkaz dnes žádným kanálem neodchází.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/** Odeslaná nabídka u nové zakázky člověka `$customer`; vrací zakázku a nabídku. */
function questionQuote(Company $company, string $customer): array
{
    $job = Jobs::create($company, $customer, 'Podlaha Horáková');
    $quote = CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();

    return [$job, $quote];
}

function questionToken(Company $company, string $job, string $person): string
{
    return app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $person);
}

/**
 * Skrytá pole formuláře dotazu, jak je stránka vykreslila (`$index`-tý formulář).
 *
 * @return array<string, string>
 */
function questionForm(string $token, int $index = 0): array
{
    $html = new DOMDocument;
    @$html->loadHTML('<?xml encoding="utf-8"?>'.test()->get("/p/{$token}")->assertOk()->content());
    $xpath = new DOMXPath($html);
    $form = $xpath->query("//form[input[@name='step'][@value='ask']]")->item($index) ?? throw new LogicException('Formulář dotazu na stránce není.');
    $fields = [];
    foreach ($xpath->query('.//input', $form) ?: [] as $input) {
        if ($input instanceof DOMElement) {
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }
    }

    return $fields;
}

/** @param array<string, string> $form */
function questionAsk(string $token, array $form, string $text = 'Šlo by to zatím jen v obýváku?'): TestResponse
{
    return test()->post("/p/{$token}", [...$form, 'text' => $text]);
}

/** @return list<RoomMessage> příchozí zprávy portálu ve firmě */
function questionMessages(Company $company): array
{
    return CompanyContext::run($company->id, fn () => array_values(RoomMessage::query()->where('channel', 'portal')->orderBy('created_at')->get()->all()));
}

it('dotaz jde přes karanténu jako příchozí zpráva do místnosti autora, kontaktní osoba píše do své', function (bool $viaContact) {
    $company = Companies::create('Hájek podlahy');
    $customer = People::create($company, 'Jana Horáková', '+420777000111');
    [$job] = questionQuote($company, $customer);
    $author = $customer;
    if ($viaContact) {
        $author = People::create($company, 'Petr Výbor', '+420777000222');
        Jobs::run($company, new AddJobContact($job, $author));
    }
    $token = questionToken($company, $job, $author);

    questionAsk($token, questionForm($token))->assertRedirect("/p/{$token}")->assertStatus(303);
    $messages = questionMessages($company);
    $room = CompanyContext::run($company->id, fn () => DB::table('rooms')->where('id', $messages[0]->room_id)->value('person_id'));

    expect($messages)->toHaveCount(1)
        ->and($messages[0]->direction)->toBe(MessageDirection::Inbound)
        ->and($messages[0]->author_kind)->toBe(AuthorKind::Customer)
        ->and($messages[0]->author_person_id)->toBe($author)
        ->and($messages[0]->body)->toBe('Šlo by to zatím jen v obýváku?')
        ->and($messages[0]->quarantine)->not->toBeNull()
        ->and($room)->toBe($author)
        ->and(array_column(CompanyActions::events($company, 'room.message_received'), 'payload'))->toEqual([['room_id' => $messages[0]->room_id, 'channel' => 'portal']]);
})->with(['zákazník' => [false], 'kontaktní osoba' => [true]]);

it('dvojí odeslání téhož formuláře uloží dotaz jednou', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = People::create($company, 'Jana Horáková', '+420777000111');
    [$job] = questionQuote($company, $customer);
    $token = questionToken($company, $job, $customer);
    $form = questionForm($token);

    questionAsk($token, $form)->assertStatus(303);
    questionAsk($token, $form)->assertStatus(303);

    expect(questionMessages($company))->toHaveCount(1);
});

it('dotaz jde jen k odeslané nabídce zakázky odkazu, jinak stránka neplatného odkazu', function (Closure $subject) {
    $company = Companies::create('Hájek podlahy');
    $customer = People::create($company, 'Jana Horáková', '+420777000111');
    [$job, $quote] = questionQuote($company, $customer);
    $token = questionToken($company, $job, $customer);
    $form = [...questionForm($token), 'subject' => $subject($company, $customer, $job, $quote)];

    questionAsk($token, $form)->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect(questionMessages($company))->toBe([]);
})->with([
    'nabídka jiné zakázky téhož zákazníka' => [fn (Company $company, string $customer) => questionQuote($company, $customer)[1]],
    'neodeslaná nabídka zakázky odkazu' => [fn (Company $company, string $customer, string $job) => CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id']],
    'neznámé ID' => [fn () => (string) Str::uuid7()],
]);

it('krok dotazu bez pole textu vrátí stránku neplatného odkazu', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = People::create($company, 'Jana Horáková', '+420777000111');
    [$job] = questionQuote($company, $customer);
    $token = questionToken($company, $job, $customer);

    test()->post("/p/{$token}", questionForm($token))->assertNotFound()->assertSee('Tento odkaz už neplatí');

    expect(questionMessages($company))->toBe([]);
});

it('jeden odkaz pošle nejvýš 10 dotazů za minutu, další dostane 429 a neuloží se', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = People::create($company, 'Jana Horáková', '+420777000111');
    [$job] = questionQuote($company, $customer);
    $token = questionToken($company, $job, $customer);
    $form = questionForm($token);

    foreach (range(1, 10) as $_) {
        questionAsk($token, [...$form, 'key' => (string) Str::uuid7()])->assertStatus(303);
    }

    questionAsk($token, [...$form, 'key' => (string) Str::uuid7()])->assertStatus(429);
    expect(questionMessages($company))->toHaveCount(10);
});

it('po odmítnutí zůstane rozepsaný text ve formuláři své nabídky a pole má strop délky', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = People::create($company, 'Jana Horáková', '+420777000111');
    [$job] = questionQuote($company, $customer);
    $token = questionToken($company, $job, $customer);
    $form = questionForm($token);
    questionAsk($token, $form)->assertStatus(303);

    // Týž klíč s jiným textem (zpět v prohlížeči a úprava) se neuloží.
    $page = questionAsk($token, $form, 'A co ložnice?')->assertStatus(422)->assertSee(__('portal.rejection.question_not_received'));

    expect($page->content())->toContain('maxlength="10000"')->toContain('>A co ložnice?</textarea>');
});

it('stránka nabízí dotaz jen u odeslané nabídky', function () {
    $company = Companies::create('Hájek podlahy');
    $customer = People::create($company, 'Jana Horáková', '+420777000111');
    [$job, $quote] = questionQuote($company, $customer);
    CompanyActions::run($company, new CreateQuote($job, Quotes::content()));
    $token = questionToken($company, $job, $customer);

    expect(questionForm($token)['subject'])->toBe($quote)
        ->and(fn () => questionForm($token, 1))->toThrow(LogicException::class);
});

it('prázdný, příliš dlouhý nebo nečitelný dotaz se neuloží a zákazník dostane text pro sebe', function (string $text) {
    $company = Companies::create('Hájek podlahy');
    $customer = People::create($company, 'Jana Horáková', '+420777000111');
    [$job] = questionQuote($company, $customer);
    $token = questionToken($company, $job, $customer);

    questionAsk($token, questionForm($token), $text)->assertStatus(422)->assertSee(__('portal.rejection.invalid_text'));

    expect(questionMessages($company))->toBe([]);
})->with([
    'prázdný' => ['   '],
    'příliš dlouhý' => [str_repeat('a', 10001)],
    'znak NUL' => ["Dobrý\0den"],
    'neplatné UTF-8' => ["\xC3\x28"],
]);

it('odpověď na dotaz z portálu jde kanálem, kterým autor psal naposledy jinudy, bez něj SMS', function (?string $earlier, string $reply) {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = $earlier === null ? People::create($company, 'Jan Novák', '+420731000111') : Outbound::customer($company, $earlier)['person'];
    [$job] = questionQuote($company, $customer);
    $token = questionToken($company, $job, $customer);
    questionAsk($token, questionForm($token))->assertStatus(303);
    $question = questionMessages($company)[0];

    $result = Outbound::send($company, $question->room_id, new HandoffTemplate, InitiatedBy::Reply, $question->id);

    expect(Outbound::message($company, Outbound::queued($company, $result)->id)->channel)->toBe($reply);
})->with([
    'po e-mailu e-mailem' => ['email', 'email'],
    'po SMS přes SMS' => ['sms', 'sms'],
    'po hovoru SMS' => ['phone', 'sms'],
    'bez jiné zprávy SMS' => [null, 'sms'],
]);

it('o kanálu odpovědi rozhoduje poslední z dřívějších zpráv autora, ne první', function (string $first, string $last) {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($company, $first);
    Outbound::write($company, $customer, $last);
    [$job] = questionQuote($company, $customer['person']);
    $token = questionToken($company, $job, $customer['person']);
    questionAsk($token, questionForm($token))->assertStatus(303);
    $question = questionMessages($company)[0];

    $result = Outbound::send($company, $question->room_id, new HandoffTemplate, InitiatedBy::Reply, $question->id);

    expect(Outbound::message($company, Outbound::queued($company, $result)->id)->channel)->toBe($last);
})->with([
    'e-mail, pak SMS' => ['email', 'sms'],
    'SMS, pak e-mail' => ['sms', 'email'],
]);

it('kontaktní osobě se neodpovídá kanálem zákazníka: bez vlastní jiné zprávy dostane SMS', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($company, 'email');
    [$job] = questionQuote($company, $customer['person']);
    $contact = People::create($company, 'Petr Výbor', '+420777000222');
    Jobs::run($company, new AddJobContact($job, $contact));
    $token = questionToken($company, $job, $contact);
    questionAsk($token, questionForm($token))->assertStatus(303);
    $question = questionMessages($company)[0];

    $result = Outbound::send($company, $question->room_id, new HandoffTemplate, InitiatedBy::Reply, $question->id);

    expect(Outbound::message($company, Outbound::queued($company, $result)->id)->channel)->toBe('sms')
        ->and(Outbound::roomPerson($company, $question->room_id))->toBe($contact);
});

it('zákazníkovi se neodpovídá kanálem, kterým za něj psala kontaktní osoba', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = People::create($company, 'Jana Horáková', '+420777000111');
    [$job] = questionQuote($company, $customer);
    $contact = People::create($company, 'Petr Výbor', '+420777000222');
    Jobs::run($company, new AddJobContact($job, $contact));
    Rooms::receive($company, new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Píšu za paní Horákovou.', senderPersonId: $contact, roomPersonId: $customer));
    $token = questionToken($company, $job, $customer);
    questionAsk($token, questionForm($token))->assertStatus(303);
    $question = questionMessages($company)[0];

    $result = Outbound::send($company, $question->room_id, new HandoffTemplate, InitiatedBy::Reply, $question->id);

    expect(Outbound::message($company, Outbound::queued($company, $result)->id)->channel)->toBe('sms');
});

it('zpráva, kterou řemeslník nasdílel za zákazníka, kanál odpovědi neurčí: jde SMS', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = People::create($company, 'Jana Horáková', '+420777000111');
    [$job] = questionQuote($company, $customer);
    Rooms::receive($company, new IncomingMessage('share', 'app', (string) Str::uuid7(), 'Psala mi na WhatsApp.', senderPersonId: $customer, authorKind: AuthorKind::Tradesman), Rules::tradesman($company));
    $token = questionToken($company, $job, $customer);
    questionAsk($token, questionForm($token))->assertStatus(303);
    $question = questionMessages($company)[0];

    $result = Outbound::send($company, $question->room_id, new HandoffTemplate, InitiatedBy::Reply, $question->id);

    expect(Outbound::message($company, Outbound::queued($company, $result)->id)->channel)->toBe('sms');
});
