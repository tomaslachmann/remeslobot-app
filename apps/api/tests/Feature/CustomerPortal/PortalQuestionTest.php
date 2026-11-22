<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Rooms\AuthorKind;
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
use Tests\Support\Rules;

/*
 * „Mám dotaz“ k nabídce v portálu (#274, část D): dotaz jde jedinou cestou příchozích zpráv (`Inbox::receive`,
 * kanál `portal`) do místnosti zákazníka zakázky a tah nad ním připraví návrh řemeslníkovi (#31). Odesílatel
 * a místnost jsou jen z odkazu. Odpověď jde posledním jiným kanálem místnosti (rozhodnutí orchestrátora
 * 22. 11. 2026); odkaz dnes žádným kanálem neodchází.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/** Odeslaná nabídka u nové zakázky člověka `$customer`; vrací zakázku a nabídku. */
function questionQuote(Company $company, string $customer): array
{
    $job = Jobs::create($company, $customer, 'Podlaha Horáková');
    $quote = CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, new SendQuote($quote, 1))->ok())->toBeTrue();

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

it('zákazník i kontaktní osoba pošlou dotaz do místnosti zákazníka jako příchozí zprávu, ze které začne tah', function (bool $viaContact) {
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
        ->and($room)->toBe($customer)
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

it('odpověď na dotaz z portálu jde posledním jiným kanálem místnosti, bez něj SMS', function (?string $earlier, string $reply) {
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
