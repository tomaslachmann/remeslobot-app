<?php

use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Releases\ApologyNoSlotsTemplate;
use App\Domain\Appointments\Releases\ApologyTwoSlotsTemplate;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesTopic;
use App\Domain\Rooms\Outbound\TemplateAreas\MessageReceipts\MessageReceiptsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateKind;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateRules;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RuleTargets;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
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
    return CompanyContext::run($company->id, fn () => app(NeverInitiateRules::class)->forbidding(app(RuleTargets::class)->of(Rules::customer($person)), $area)?->sentence);
}

it('dohoda s oblastí i bez ní se uloží; oblast null je dohoda bez oblasti', function (array $params, array $stored) {
    $a = Companies::create('Hájek podlahy');

    $id = Rules::id(Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, $params));

    expect(json_decode(Rules::stored($a, $id)['params'], true))->toEqual($stored);
})->with([
    'oblast zpráv' => [['forbids' => true, 'topic' => 'messages'], ['forbids' => true, 'topic' => 'messages']],
    'oblast peněz' => [['topic' => 'money', 'forbids' => false], ['forbids' => false, 'topic' => 'money']],
    'bez oblasti' => [['forbids' => true], ['forbids' => true]],
    'oblast null' => [['forbids' => true, 'topic' => null], ['forbids' => true]],
]);

it('neplatné parametry odmítne a nic nezapíše', function (array $params) {
    $a = Companies::create('Hájek podlahy');

    $result = Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, $params);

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
    Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);

    expect(forbiddingSentence($a, $novak, 'money'))->toBe('Sama nezahajuj zprávy o penězích.')
        ->and(forbiddingSentence($a, $novak, null))->toBe('Sama nezahajuj zprávy o penězích.')
        ->and(forbiddingSentence($a, $novak, 'appointments'))->toBeNull()
        ->and(forbiddingSentence($a, $novak, 'messages'))->toBeNull()
        ->and(forbiddingSentence($a, (string) Str::uuid7(), 'money'))->toBeNull();
});

it('konkrétnější dohoda jiné oblasti obecnější zákaz nezruší', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, ['forbids' => false, 'topic' => 'messages']);

    expect(forbiddingSentence($a, $novak, 'messages'))->toBeNull()
        ->and(forbiddingSentence($a, $novak, 'appointments'))->toBe('Sama nezahajuj zprávy.')
        ->and(forbiddingSentence($a, $novak, null))->toBe('Sama nezahajuj zprávy.');
});

it('konkrétnější dohoda bez oblasti zákaz firmy zruší pro každou oblast („Novákovi piš“)', function (?string $area) {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    Rules::agree($a, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, ['forbids' => false]);

    expect(forbiddingSentence($a, $novak, $area))->toBeNull()
        ->and(forbiddingSentence($a, (string) Str::uuid7(), $area))->toBe('Sama nezahajuj zprávy.');
})->with(['zprávy' => 'messages', 'termíny' => 'appointments', 'neznámá oblast' => null]);

it('šablony, které nic neslibují, mají téma: termíny, nebo potvrzení přijetí', function (string $template, string $topic) {
    expect(app($template)->topic())->toBe($topic);
})->with([
    'připomenutí domluveného termínu' => [TomorrowConfirmTemplate::class, AppointmentsArea::class],
    'omluva bez časů' => [ApologyNoSlotsTemplate::class, AppointmentsArea::class],
    'omluva se dvěma časy' => [ApologyTwoSlotsTemplate::class, AppointmentsArea::class],
    'potvrzení přijetí' => [ReceiptConfirmationTemplate::class, MessageReceiptsArea::class],
]);

it('každá šablona v registru má téma, žádná nespadne pod každý zákaz jen proto, že ho zapomněla (review #1398 k2 L1)', function () {
    $templates = app(MessageTemplates::class)->all();

    expect($templates)->not->toBe([]);
    foreach ($templates as $template) {
        expect($template->topic())->not->toBeNull("Šablona {$template->name()} nemá téma.");
    }
});

it('kanonickou větu skládá druh z parametrů, věta volajícího se nepoužije (#260 b3)', function (array $params, string $sentence) {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');

    $agreed = Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, $params);

    expect(Rules::version($a, Rules::id($agreed))->canonical_sentence)->toBe($sentence)
        ->and(app(NeverInitiateKind::class)->sentence($params))->toBe($sentence);
})->with([
    'zákaz' => [['forbids' => true], 'Sama nezahajuj zprávy.'],
    'zákaz peněz' => [['forbids' => true, 'topic' => 'money'], 'Sama nezahajuj zprávy o penězích.'],
    'zákaz ostatních zpráv' => [['forbids' => true, 'topic' => 'messages'], 'Sama nezahajuj zprávy o ostatním.'],
    'zrušení' => [['forbids' => false], 'Zákaz zahajovat zprávy tu neplatí.'],
    'zrušení pro termíny' => [['forbids' => false, 'topic' => 'appointments'], 'Zákaz zahajovat zprávy o termínech tu neplatí.'],
]);

it('věta se skládá jen z ověřených parametrů: oblast mimo seznam je chyba kódu, ne slovo ve větě', function () {
    expect(fn () => app(NeverInitiateKind::class)->sentence(['forbids' => true, 'topic' => 'warranty']))->toThrow(LogicException::class);
});

it('oblast řekne, o čem její zprávy jsou, a popis druhu pro model je jmenuje (#260 b3)', function () {
    $areas = app(TemplateAreas::class);

    expect(array_map($areas->about(...), ['appointments', 'money', 'messages', 'warranty']))->toBe(['o termínech', 'o penězích', 'o ostatním', null])
        ->and(app(NeverInitiateKind::class)->guide())->toContain('money = zprávy o penězích')->toContain('appointments = zprávy o termínech')->toContain('messages = zprávy o ostatním');
});

it('slibující šablona má téma své oblasti', function () {
    expect(app(ReminderTemplate::class)->topic())->toBe(AppointmentsArea::class);
});

it('oblasti dohody jsou z registru oblastí zpráv: nová oblast se dá zakázat a drží zprávu bez známé oblasti', function () {
    // Oblasti, kterými jde označit vlastní text, před přidáním testovací: nová přibude na konec.
    $before = app(TemplateAreas::class)->topicNames();
    app()->instance('test.area.warranty', new class implements DescribesTopic
    {
        public function name(): string
        {
            return 'warranty';
        }

        public function about(): string
        {
            return 'o záruce';
        }

        public function topicAbout(): string
        {
            return 'záruky';
        }

        public function markers(): array
        {
            return [];
        }
    });
    app()->tag(['test.area.warranty'], RoomsServiceProvider::TEMPLATE_AREAS);
    app()->forgetInstance(TemplateAreas::class);
    app()->forgetInstance(RuleKinds::class);
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '+420777123456');

    $agreed = Rules::agree($a, 'never_initiate', 'person', $novak, Rules::COMPOSED, ['forbids' => true, 'topic' => 'warranty']);

    expect(Rules::id($agreed))->toBeString()
        ->and(forbiddingSentence($a, $novak, 'warranty'))->toBe('Sama nezahajuj zprávy o záruce.')
        ->and(forbiddingSentence($a, $novak, null))->toBe('Sama nezahajuj zprávy o záruce.')
        ->and(forbiddingSentence($a, $novak, 'money'))->toBeNull()
        ->and(json_decode(app(WriteCustomerTool::class)->definition()->parametersSchema, true)['properties']['topic']['enum'])->toBe([...$before, 'warranty']);
});

// Připomínání nabídek je i o penězích (#56): mluví o něm dohoda o něm samém i dohoda o penězích.
it('zákaz pro připomenutí nabídky: užší rozsah, na témž rozsahu poslední slovo řemeslníka; jiné zprávy o penězích se neřídí jí', function (array $agreed, ?string $followUp, ?string $money) {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '+420777123456');
    foreach ($agreed as [$scope, $topic, $forbids]) {
        Rules::id(Rules::agree($a, 'never_initiate', $scope, $scope === 'person' ? $novak : null, Rules::COMPOSED, ['forbids' => $forbids, ...($topic === null ? [] : ['topic' => $topic])]));
    }

    expect(forbiddingSentence($a, $novak, 'quote_follow_ups'))->toBe($followUp)
        ->and(forbiddingSentence($a, $novak, 'money'))->toBe($money);
})->with([
    'peníze' => [[['company', 'money', true]], 'Sama nezahajuj zprávy o penězích.', 'Sama nezahajuj zprávy o penězích.'],
    'jen nabídky' => [[['company', 'quote_follow_ups', true]], 'Sama nezahajuj zprávy o připomínání odeslaných nabídek zákazníkům.', null],
    'peníze ne, nabídky ano' => [[['company', 'money', true], ['company', 'quote_follow_ups', false]], null, 'Sama nezahajuj zprávy o penězích.'],
    'nabídky ano, peníze ne až později: platí poslední slovo' => [[['company', 'quote_follow_ups', false], ['company', 'money', true]], 'Sama nezahajuj zprávy o penězích.', 'Sama nezahajuj zprávy o penězích.'],
    'firma nabídky ano, člověk peníze ne' => [[['company', 'quote_follow_ups', false], ['person', 'money', true]], 'Sama nezahajuj zprávy o penězích.', 'Sama nezahajuj zprávy o penězích.'],
    'firma nic, člověk nabídky ano' => [[['company', null, true], ['person', 'quote_follow_ups', false]], null, 'Sama nezahajuj zprávy.'],
    'termíny' => [[['company', 'appointments', true]], null, null],
]);

it('zrušení zákazu pro připomínání nabídek má smysl i proti zákazu o penězích a naopak, proti jinému ne', function (string $lifted, string $banned, bool $changes) {
    $reason = app(NeverInitiateKind::class)->unchanged(['forbids' => false, 'topic' => $lifted], 30, [['params' => ['forbids' => true, 'topic' => $banned], 'specificity' => 10]]);

    expect($reason === null)->toBe($changes);
})->with([
    'nabídky, zákaz peněz' => ['quote_follow_ups', 'money', true],
    'nabídky, zákaz nabídek' => ['quote_follow_ups', 'quote_follow_ups', true],
    'nabídky, zákaz termínů' => ['quote_follow_ups', 'appointments', false],
    'peníze, zákaz nabídek' => ['money', 'quote_follow_ups', true],
]);

// Obě dohody mohou platit vedle sebe i s pozdějším zákazem (sloučení lidí odporující neukončí): rozhoduje novější.
it('na témž rozsahu rozhoduje z dohod o penězích a o připomínání nabídek novější', function (bool $moneyNewer) {
    $agreement = fn (string $topic, bool $forbids, int $minute): RuleInEffect => RuleInEffect::agreement('never_initiate', $topic, ['forbids' => $forbids, 'topic' => $topic], "v-{$topic}", 'company', 'firma', CarbonImmutable::parse("2026-11-23 10:0{$minute}"), "r-{$topic}", RuleOrigin::Sentence, null, false);
    $money = $agreement('money', true, $moneyNewer ? 2 : 1);
    $followUps = $agreement('quote_follow_ups', false, $moneyNewer ? 1 : 2);

    expect(AreaAgreements::onTopics($moneyNewer ? [$money, $followUps] : [$followUps, $money], app(MessageAreas::class)->covering('quote_follow_ups')))->toBe($moneyNewer ? $money : $followUps);
})->with(['novější peníze' => [true], 'novější nabídky' => [false]]);

it('nová dohoda o širší oblasti odporuje opačné dohodě o užší, která do ní patří; užší ani cizí oblast ne', function (array $new, array $old, ?AgreementRelation $relation) {
    expect(app(NeverInitiateKind::class)->relation($new, $old))->toBe($relation);
})->with([
    'zákaz peněz proti „nabídky ano“' => [['forbids' => true, 'topic' => 'money'], ['forbids' => false, 'topic' => 'quote_follow_ups'], AgreementRelation::Contradicts],
    '„peníze ano“ proti zákazu nabídek' => [['forbids' => false, 'topic' => 'money'], ['forbids' => true, 'topic' => 'quote_follow_ups'], AgreementRelation::Contradicts],
    'zákaz peněz k zákazu nabídek' => [['forbids' => true, 'topic' => 'money'], ['forbids' => true, 'topic' => 'quote_follow_ups'], null],
    '„nabídky ano“ proti zákazu peněz' => [['forbids' => false, 'topic' => 'quote_follow_ups'], ['forbids' => true, 'topic' => 'money'], null],
    'zákaz termínů proti „nabídky ano“' => [['forbids' => true, 'topic' => 'appointments'], ['forbids' => false, 'topic' => 'quote_follow_ups'], null],
    'zákaz peněz proti „termíny ano“' => [['forbids' => true, 'topic' => 'money'], ['forbids' => false, 'topic' => 'appointments'], null],
]);
