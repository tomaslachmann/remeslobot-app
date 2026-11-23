<?php

use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Releases\ApologyNoSlotsTemplate;
use App\Domain\Appointments\Releases\ApologyTwoSlotsTemplate;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateKind;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateRules;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Dohoda „nikdy nezahajuj“ s oblastí (`never_initiate`, #260 část b1): volitelná oblast (`appointments`, `money`,
 * `messages`) omezí dohodu na zprávy té oblasti. O zahajované zprávě rozhodne nejkonkrétnější dohoda, která se na ni
 * vztahuje (bez oblasti, nebo s oblastí zprávy). Zprávu bez známé oblasti drží každý zákaz (orchestrátor 22. 11. 2026:
 * „Při pochybnosti se zpráva zastaví“). Oblast zprávy je téma její šablony. Vynucení na hranici a v myšlení:
 * NeverInitiateTest.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dohoda s oblastí, bez oblasti, `topic: null` | uloží se s oblastí, bez ní, bez ní |
 * | neznámá oblast, klíč navíc, `forbids` není ano/ne | `invalid_rule_params`, nic |
 * | člověk: jen oblast peněz | zakáže zprávu o penězích a zprávu bez známé oblasti; termín ne |
 * | firma „nikdy nezahajuj“ a člověk „o ostatních zprávách piš“ | ostatní zprávy projdou, termín a neznámá oblast ne |
 * | firma „nikdy nezahajuj“ a člověk „piš“ | nic nezakazuje (konkrétnější vyhrává), ani neznámou oblast |
 * | jiný člověk | dohoda člověka ho nedrží |
 * | téma šablon, které nic neslibují | připomenutí termínu a omluvy o termínech, potvrzení přijetí v ostatních zprávách |
 * | nová oblast v registru oblastí zpráv | dohoda ji přijme a zprávu bez známé oblasti v ní drží, `write_customer` ji nabídne (review #1398 L2) |
 */

/** Dohoda „nikdy nezahajuj“, která zprávu oblasti `$area` pro zákazníka `$person` zakazuje, jako její věta, nebo `null`. */
function forbiddingSentence(Company $company, string $person, ?string $area): ?string
{
    return CompanyContext::run($company->id, fn () => app(NeverInitiateRules::class)->forbidding(Rules::customer($person), $area)?->sentence);
}

it('dohoda s oblastí i bez ní se uloží; oblast null je dohoda bez oblasti', function (array $params, array $stored) {
    $a = Companies::create('Hájek podlahy');

    $id = Rules::id(Rules::agree($a, 'never_initiate', 'company', null, 'Zákazníkům sama nepiš.', $params));

    expect(json_decode(Rules::stored($a, $id)['params'], true))->toEqual($stored);
})->with([
    'oblast zpráv' => [['forbids' => true, 'topic' => 'messages'], ['forbids' => true, 'topic' => 'messages']],
    'oblast peněz' => [['topic' => 'money', 'forbids' => false], ['forbids' => false, 'topic' => 'money']],
    'bez oblasti' => [['forbids' => true], ['forbids' => true]],
    'oblast null' => [['forbids' => true, 'topic' => null], ['forbids' => true]],
]);

it('neplatné parametry odmítne a nic nezapíše', function (array $params) {
    $a = Companies::create('Hájek podlahy');

    $result = Rules::agree($a, 'never_initiate', 'company', null, 'Zákazníkům sama nepiš.', $params);

    expect($result->ok())->toBeFalse()
        ->and($result->data['code'] ?? null)->toBe('invalid_rule_params')
        ->and(Rules::inEffect($a, 'never_initiate', Rules::customer((string) Str::uuid7())))->toBeNull();
})->with([
    'neznámá oblast' => [['forbids' => true, 'topic' => 'reviews']],
    'oblast není text' => [['forbids' => true, 'topic' => ['messages']]],
    'klíč navíc' => [['forbids' => true, 'topic' => 'messages', 'channel' => 'sms']],
    'forbids není ano/ne' => [['forbids' => 'yes', 'topic' => 'messages']],
    'bez forbids' => [['topic' => 'messages']],
]);

it('dohoda člověka jen pro oblast peněz zakáže zprávu o penězích a zprávu bez známé oblasti', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    Rules::agree($a, 'never_initiate', 'person', $novak, 'Panu Novákovi sama nepiš o penězích.', ['forbids' => true, 'topic' => 'money']);

    expect(forbiddingSentence($a, $novak, 'money'))->toBe('Panu Novákovi sama nepiš o penězích.')
        ->and(forbiddingSentence($a, $novak, null))->toBe('Panu Novákovi sama nepiš o penězích.')
        ->and(forbiddingSentence($a, $novak, 'appointments'))->toBeNull()
        ->and(forbiddingSentence($a, $novak, 'messages'))->toBeNull()
        ->and(forbiddingSentence($a, (string) Str::uuid7(), 'money'))->toBeNull();
});

it('konkrétnější dohoda jiné oblasti obecnější zákaz nezruší', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    Rules::agree($a, 'never_initiate', 'company', null, 'Zákazníkům sama nikdy nepiš.', ['forbids' => true]);
    Rules::agree($a, 'never_initiate', 'person', $novak, 'Novákovi ostatní zprávy klidně posílej.', ['forbids' => false, 'topic' => 'messages']);

    expect(forbiddingSentence($a, $novak, 'messages'))->toBeNull()
        ->and(forbiddingSentence($a, $novak, 'appointments'))->toBe('Zákazníkům sama nikdy nepiš.')
        ->and(forbiddingSentence($a, $novak, null))->toBe('Zákazníkům sama nikdy nepiš.');
});

it('konkrétnější dohoda bez oblasti zákaz firmy zruší pro každou oblast („Novákovi piš“)', function (?string $area) {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    Rules::agree($a, 'never_initiate', 'company', null, 'Zákazníkům sama nikdy nepiš.', ['forbids' => true]);
    Rules::agree($a, 'never_initiate', 'person', $novak, 'Novákovi piš.', ['forbids' => false]);

    expect(forbiddingSentence($a, $novak, $area))->toBeNull()
        ->and(forbiddingSentence($a, (string) Str::uuid7(), $area))->toBe('Zákazníkům sama nikdy nepiš.');
})->with(['zprávy' => 'messages', 'termíny' => 'appointments', 'neznámá oblast' => null]);

it('šablony, které nic neslibují, mají téma: termíny, nebo ostatní zprávy', function (string $template, string $topic) {
    expect(app($template)->area())->toBeNull()
        ->and(app($template)->topic())->toBe($topic);
})->with([
    'připomenutí domluveného termínu' => [TomorrowConfirmTemplate::class, AppointmentsArea::class],
    'omluva bez časů' => [ApologyNoSlotsTemplate::class, AppointmentsArea::class],
    'omluva se dvěma časy' => [ApologyTwoSlotsTemplate::class, AppointmentsArea::class],
    'potvrzení přijetí' => [ReceiptConfirmationTemplate::class, MessagesArea::class],
]);

it('každá šablona v registru má téma, žádná nespadne pod každý zákaz jen proto, že ho zapomněla (review #1398 k2 L1)', function () {
    $templates = app(MessageTemplates::class)->all();

    expect($templates)->not->toBe([]);
    foreach ($templates as $template) {
        expect($template->topic())->not->toBeNull("Šablona {$template->name()} nemá téma.");
    }
});

it('oblast řekne, o čem její zprávy jsou, a popis druhu pro model je jmenuje (#260 b3)', function () {
    $areas = app(TemplateAreas::class);

    expect(array_map($areas->about(...), ['appointments', 'money', 'messages', 'warranty']))->toBe(['o termínech', 'o penězích', 'o ostatním než termínech a penězích', null])
        ->and(app(NeverInitiateKind::class)->guide())->toContain('money = zprávy o penězích')->toContain('appointments = zprávy o termínech')->toContain('messages = zprávy o ostatním než termínech a penězích');
});

it('slibující šablona má téma své oblasti', function () {
    expect(app(ReminderTemplate::class)->topic())->toBe(AppointmentsArea::class);
});

it('oblasti dohody jsou z registru oblastí zpráv: nová oblast se dá zakázat a drží zprávu bez známé oblasti', function () {
    app()->instance('test.area.warranty', new class implements TemplateArea
    {
        public function name(): string
        {
            return 'warranty';
        }

        public function about(): string
        {
            return 'o záruce';
        }
    });
    app()->tag(['test.area.warranty'], RoomsServiceProvider::TEMPLATE_AREAS);
    app()->forgetInstance(TemplateAreas::class);
    app()->forgetInstance(RuleKinds::class);
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '+420777123456');

    $agreed = Rules::agree($a, 'never_initiate', 'person', $novak, 'Panu Novákovi sama nepiš o záruce.', ['forbids' => true, 'topic' => 'warranty']);

    expect(Rules::id($agreed))->toBeString()
        ->and(forbiddingSentence($a, $novak, 'warranty'))->toBe('Panu Novákovi sama nepiš o záruce.')
        ->and(forbiddingSentence($a, $novak, null))->toBe('Panu Novákovi sama nepiš o záruce.')
        ->and(forbiddingSentence($a, $novak, 'money'))->toBeNull()
        ->and(json_decode(app(WriteCustomerTool::class)->definition()->parametersSchema, true)['properties']['topic']['enum'])->toBe(['appointments', 'money', 'messages', 'warranty']);
});
