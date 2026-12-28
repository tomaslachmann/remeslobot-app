<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Context\CustomerAgreements\CustomerAgreements;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Job;
use App\Domain\People\Groups\PersonGroup;
use App\Domain\People\Groups\PersonGroups;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateRules;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\RuleTargets;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\MoneyTopicTemplate;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Skupina stálý/nový zákazník a dohoda na rozsahu skupiny (#260 část b2, řádek 2 tabulky). Stálý zákazník má aspoň dvě
 * zaplacené zakázky (CONTEXT: Skupina), ostatní jsou noví; zaplacená je zakázka, jejíž vystavené doklady jsou všechny
 * uhrazené. Cíl dohod zákazníka skupinu nese (`PersonScopeType::resolve()`), takže ji drží zastavení zprávy i složka.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník bez zakázek; s jednou zaplacenou a jednou nezaplacenou; se dvěma zaplacenými | nový; nový; stálý |
 * | dvě zakázky, každá s fakturou celou dobropisovanou, nic nezaplaceno (#54, rozhodl zakladatel) | stálý |
 * | „Stálým zákazníkům neposílej urgence“ (skupina `regular`, téma `money`), upomínka na fakturu stálému zákazníkovi | `agreement_forbids`, nic se nezařadí |
 * | táž dohoda, upomínka novému zákazníkovi | zařadí se |
 * | složka místnosti stálého zákazníka | `who.person.groups` je `regular` |
 * | cíl zákazníka u zakázky | nese zakázku i skupinu; `forJob()` skupinu nepočítá znovu |
 * | složka zakázky stálého zákazníka | cíl dohod nese roli i skupinu |
 * | zákazník s rolemi zákazník a prodejna, dvě zaplacené zakázky | stálý |
 * | člověk jen s rolí účetní (review #1421 S1) | žádná skupina; zákaz na `group:new` jeho zprávu nezastaví, složka skupinu neřekne |
 * | volná dohoda na `group:regular`, tah zákazníka | blok jen pro zákazníka ji má u stálého, u nového ne |
 * | zpráva zařazená novému zákazníkovi, pak druhá zaplacená zakázka | převzetí ji stáhne `agreement_forbids` (skupina se počítá znovu) |
 * | zákaz na osobě (téma `appointments`) a na `group:regular` (téma `money`) | platí vedle sebe; nahrazení zákazu na osobě zákaz skupiny nezruší |
 * | zákaz na `group:new`, myšlení novému zákazníkovi šablonou / vlastním textem | `agreement_forbids`, zákazníkovi nic |
 *
 * Výklad: věta řádku jmenuje „urgence“; test ji vede jako zákaz zpráv o penězích (téma `money`), upomínka na fakturu je
 * testovací šablona s tím tématem. „Teď“ je úterý 3. 11. 2026 10:00 (odchozí zprávy).
 */

uses(CleanDatabase::class);

/** Zákaz peněz: kanonická věta, kterou skládá druh z parametrů (#260 b3). */
const REGULAR_BAN = 'Sama nezahajuj zprávy o penězích.';

const NEW_BAN = 'Sama nezahajuj zprávy.';

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at('2026-11-03 10:00');
});

afterEach(function () {
    Outbound::resetClock();
});

/** Zakázka člověka `$person` s vystavenou fakturou; s `$paid` ji tradesman `$owner` zaplatí celou. */
function groupJob(Company $company, string $person, bool $paid): void
{
    $document = DocumentDrafts::create($company, job: Jobs::create($company, $person));
    $issued = CompanyActions::run($company, new IssueDocumentContent($document, lumpSum: 237500));
    expect($issued->ok())->toBeTrue();
    if ($paid) {
        $owner = Companies::user();
        Companies::addMember($company, $owner);
        expect(CompanyActions::run($company, new RecordManualPayment($document, null, null), actor: Actor::tradesman($company->id, $owner->id))->ok())->toBeTrue();
    }
}

/** Stálý zákazník: dvě zaplacené zakázky. */
function makeRegular(Company $company, string $person): void
{
    groupJob($company, $person, paid: true);
    groupJob($company, $person, paid: true);
}

/** @return list<string> skupiny zákazníka `$person` */
function groupsOf(Company $company, string $person): array
{
    return CompanyContext::run($company->id, fn () => array_map(fn (PersonGroup $group) => $group->value, PersonGroups::of(Person::query()->findOrFail($person))));
}

it('stálý zákazník má aspoň dvě zaplacené zakázky, ostatní jsou noví', function () {
    $a = Companies::create('Hájek podlahy');
    $none = Outbound::customer($a, 'sms', '+420731000111')['person'];
    $one = Outbound::customer($a, 'sms', '+420731000222')['person'];
    $two = Outbound::customer($a, 'sms', '+420731000333')['person'];
    groupJob($a, $one, paid: true);
    groupJob($a, $one, paid: false);
    groupJob($a, $two, paid: true);
    groupJob($a, $two, paid: true);

    expect([groupsOf($a, $none), groupsOf($a, $one), groupsOf($a, $two)])->toBe([['new'], ['new'], ['regular']]);
});

it('zakázka s plně dobropisovanou fakturou se počítá jako zaplacená: dvě takové dělají stálého zákazníka (#54)', function () {
    Outbound::at('2026-11-10 10:00');
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms')['person'];
    foreach ([1, 2] as $job) {
        $invoice = DocumentDrafts::create($a, job: Jobs::create($a, $customer));
        GoldenDocuments::issue($a, $invoice, CreditNotes::INVOICE);
        expect(CreditNotes::issue($a, $invoice, [CreditNotes::quantity(1, '1'), CreditNotes::quantity(2, '8')], -1513000)->ok())->toBeTrue();
    }

    expect(groupsOf($a, $customer))->toBe(['regular']);
});

it('„Stálým zákazníkům neposílej urgence“: upomínka stálému zákazníkovi agreement_forbids, novému se zařadí', function () {
    $a = Companies::create('Hájek podlahy');
    $regular = Outbound::customer($a, 'sms', '+420731000111');
    $new = Outbound::customer($a, 'sms', '+420731000222');
    groupJob($a, $regular['person'], paid: true);
    groupJob($a, $regular['person'], paid: true);
    Rules::agree($a, 'never_initiate', 'group', 'regular', Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);

    $toRegular = Outbound::send($a, $regular['room'], new MoneyTopicTemplate, InitiatedBy::Assistant, $regular['input']);
    $toNew = Outbound::send($a, $new['room'], new MoneyTopicTemplate, InitiatedBy::Assistant, $new['input']);

    expect($toRegular->data['code'] ?? null)->toBe(ClaimMessage::AGREEMENT_FORBIDS)
        ->and(Outbound::outgoing($a, $regular['room']))->toBe([])
        ->and($toNew->ok())->toBeTrue()
        ->and(Outbound::outgoing($a, $new['room']))->toHaveCount(1);
});

it('složka místnosti stálého zákazníka řekne jeho skupinu a cíl dohod ji nese', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    groupJob($a, $customer['person'], paid: true);
    groupJob($a, $customer['person'], paid: true);

    $focus = CompanyContext::run($a->id, fn () => app(DossierSubjects::class)->get(CueSubject::ROOM)->focus($customer['room']));

    expect($focus['who']['person']['groups'])->toBe(['regular'])
        ->and($focus['rule_target']->covers('group', 'regular'))->toBeTrue();
});

it('zakázka patří ke svému zákazníkovi, jeho rolím a skupině; zákazník k cizí zakázce ne', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $job = Jobs::create($a, $customer['person']);

    $target = Rules::target($a, Job::ref($job));
    $covered = fn (RuleTarget $target): array => [$target->covers('job', strtolower($job)), $target->covers('person', strtolower($customer['person'])), $target->covers('group', 'new'), $target->covers('role', 'customer'), $target->covers('company', $a->id)];

    expect($covered($target))->toBe([true, true, true, true, true])
        ->and($covered(Rules::target($a, Person::ref($customer['person']))))->toBe([false, true, true, true, true])
        ->and($target->covers('group', 'regular'))->toBeFalse();
});

it('zákazník s víc rolemi (i prodejna) do skupiny patří (review #1421 kolo 2 L2)', function () {
    $a = Companies::create('Hájek podlahy');
    $person = People::create($a, 'Jan Novák', '+420731000555', [PersonRole::Customer, PersonRole::Shop]);
    makeRegular($a, $person);

    expect(groupsOf($a, $person))->toBe(['regular']);
});

it('složka zakázky stálého zákazníka: cíl dohod nese roli i skupinu', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    makeRegular($a, $customer['person']);
    $job = Jobs::create($a, $customer['person']);

    $target = CompanyContext::run($a->id, fn () => app(DossierSubjects::class)->get(CueSubject::JOB)->focus($job)['rule_target']);

    expect([$target->covers('job', strtolower($job)), $target->covers('role', 'customer'), $target->covers('group', 'regular')])->toBe([true, true, true]);
});

it('člověk bez role zákazník do skupiny nepatří: zákaz na nových zákaznících jeho zprávu nezastaví (review #1421 S1)', function () {
    $a = Companies::create('Hájek podlahy');
    $accountant = People::create($a, 'Eva Účetní', '+420731000444', [PersonRole::Accountant]);
    $received = Rooms::receive($a, new IncomingMessage('sms', 'telnyx', (string) Str::uuid7(), 'Posílám výpis.', senderAddress: '+420731000444'));
    $room = (string) $received->roomId;
    Rules::agree($a, 'never_initiate', 'group', 'new', Rules::COMPOSED, ['forbids' => true]);

    $sent = Outbound::send($a, $room, new ReminderTemplate, InitiatedBy::Assistant, (string) $received->messageId);
    $focus = CompanyContext::run($a->id, fn () => app(DossierSubjects::class)->get(CueSubject::ROOM)->focus($room));

    expect(groupsOf($a, $accountant))->toBe([])
        ->and($sent->ok())->toBeTrue()
        ->and($focus['who']['person']['groups'])->toBe([]);
});

it('volná dohoda na stálých zákaznících je v tahu stálého zákazníka, nového ne', function () {
    $a = Companies::create('Hájek podlahy');
    $regular = Outbound::customer($a, 'sms', '+420731000111')['person'];
    $new = Outbound::customer($a, 'sms', '+420731000222')['person'];
    makeRegular($a, $regular);
    Rules::agree($a, 'free', 'group', 'regular', 'Stálým zákazníkům nabídni přednostní termín.');
    $block = fn (string $person) => CompanyContext::run($a->id, fn () => app(CustomerAgreements::class)->briefs($person, CarbonImmutable::now(), Timezone::fromName('Europe/Prague'))[1]);

    expect($block($regular))->toContain('Stálým zákazníkům nabídni přednostní termín.')
        ->and($block($new))->toBeNull();
});

it('zpráva zařazená novému zákazníkovi: se druhou zaplacenou zakázkou ji převzetí stáhne', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    groupJob($a, $customer['person'], paid: true);
    Rules::agree($a, 'never_initiate', 'group', 'regular', Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new MoneyTopicTemplate, InitiatedBy::Assistant, $customer['input']));
    groupJob($a, $customer['person'], paid: true);

    Outbound::at('2026-11-03 10:02');
    $claim = app(Actions::class)->run(Actor::system($a->id), new ClaimMessage($message->id));

    expect($claim->data)->toMatchArray(['outcome' => 'withdrawn', 'reason' => ClaimMessage::AGREEMENT_FORBIDS]);
});

it('zákaz na osobě a zákaz na skupině s jiným tématem platí vedle sebe; nahrazení jednoho druhý nezruší', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    makeRegular($a, $customer['person']);
    $person = Rules::id(Rules::agree($a, 'never_initiate', 'person', $customer['person'], Rules::COMPOSED, ['forbids' => true, 'topic' => 'appointments']));
    Rules::agree($a, 'never_initiate', 'group', 'regular', Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);
    $forbidding = fn (string $topic) => CompanyContext::run($a->id, fn () => app(NeverInitiateRules::class)->forbidding(app(RuleTargets::class)->of(Person::ref($customer['person'])), $topic)?->sentence);
    $before = [$forbidding('appointments'), $forbidding('money')];
    Outbound::at('2026-11-03 10:05');

    Rules::agree($a, 'never_initiate', 'person', $customer['person'], Rules::COMPOSED, ['forbids' => false, 'topic' => 'appointments'], supersedes: $person);

    expect($before)->toBe(['Sama nezahajuj zprávy o termínech.', REGULAR_BAN])
        ->and([$forbidding('appointments'), $forbidding('money')])->toBe([null, REGULAR_BAN]);
});

it('zákaz na nových zákaznících: myšlení novému zákazníkovi zprávu nezahájí', function (string $tool, array $input) {
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::resetClock();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $scene = Appointments::scene();
    Rules::agree($scene->company, 'never_initiate', 'group', 'new', Rules::COMPOSED, ['forbids' => true]);
    $appointment = $scene->agreed(Appointments::slot('2026-11-10 09:00'));
    $input = $tool === SendCustomerTemplateTool::NAME ? [...$input, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]] : $input;

    WatcherThoughts::cue($scene);
    $model = FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_customer'), ReplyTurns::silent('agreement_forbids')]);
    app(AssistantTurns::class)->run($scene->company->id, 'room', WatcherThoughts::room($scene), AssistantMode::Watcher);

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TemplateGuards::AGREEMENT, NEW_BAN), true])
        ->and(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)))->toBe([]);
})->with([
    'šablona' => [SendCustomerTemplateTool::NAME, ['template_id' => TomorrowConfirmTemplate::NAME]],
    'vlastní text' => [WriteCustomerTool::NAME, ['text' => 'Dobrý den, připomínám nabídku na podlahu.', 'topic' => 'messages']],
]);
