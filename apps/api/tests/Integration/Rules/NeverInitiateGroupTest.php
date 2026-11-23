<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Events\CueSubject;
use App\Domain\People\Groups\PersonGroup;
use App\Domain\People\Groups\PersonGroups;
use App\Domain\People\Person;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rules\RuleTarget;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\InvoiceReminderTemplate;
use Tests\Support\Rules;

/*
 * Skupina stálý/nový zákazník a dohoda na rozsahu skupiny (#260 část b2, řádek 2 tabulky). Stálý zákazník má aspoň dvě
 * zaplacené zakázky (CONTEXT: Skupina), ostatní jsou noví; zaplacená je zakázka, jejíž vystavené doklady jsou všechny
 * uhrazené. Cíl dohod zákazníka skupinu nese (`RuleTarget::forCustomer()`), takže ji drží zastavení zprávy i složka.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník bez zakázek; s jednou zaplacenou a jednou nezaplacenou; se dvěma zaplacenými | nový; nový; stálý |
 * | „Stálým zákazníkům neposílej urgence“ (skupina `regular`, téma `money`), upomínka na fakturu stálému zákazníkovi | `agreement_forbids`, nic se nezařadí |
 * | táž dohoda, upomínka novému zákazníkovi | zařadí se |
 * | složka místnosti stálého zákazníka | `who.person.groups` je `regular` |
 * | cíl zákazníka u zakázky | nese zakázku i skupinu; `forJob()` skupinu nepočítá znovu |
 *
 * Výklad: věta řádku jmenuje „urgence“; test ji vede jako zákaz zpráv o penězích (téma `money`), upomínka na fakturu je
 * testovací šablona s tím tématem. „Teď“ je úterý 3. 11. 2026 10:00 (odchozí zprávy).
 */

uses(CleanDatabase::class);

const REGULAR_BAN = 'Stálým zákazníkům neposílej urgence.';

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
    CompanyActions::run($company, new IssueDocumentContent($document, lumpSum: 237500));
    if ($paid) {
        $owner = Companies::user();
        Companies::addMember($company, $owner);
        CompanyActions::run($company, new RecordManualPayment($document, null, null), actor: Actor::tradesman($company->id, $owner->id));
    }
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

it('„Stálým zákazníkům neposílej urgence“: upomínka stálému zákazníkovi agreement_forbids, novému se zařadí', function () {
    $a = Companies::create('Hájek podlahy');
    $regular = Outbound::customer($a, 'sms', '+420731000111');
    $new = Outbound::customer($a, 'sms', '+420731000222');
    groupJob($a, $regular['person'], paid: true);
    groupJob($a, $regular['person'], paid: true);
    Rules::agree($a, 'never_initiate', 'group', 'regular', REGULAR_BAN, ['forbids' => true, 'topic' => 'money']);

    $toRegular = Outbound::send($a, $regular['room'], new InvoiceReminderTemplate, InitiatedBy::Assistant, $regular['input']);
    $toNew = Outbound::send($a, $new['room'], new InvoiceReminderTemplate, InitiatedBy::Assistant, $new['input']);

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
        ->and($focus['rule_target']->groups)->toBe([PersonGroup::Regular]);
});

it('cíl zákazníka u zakázky nese zakázku, role i skupinu', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    $job = Jobs::create($a, $customer['person']);

    $target = CompanyContext::run($a->id, fn () => RuleTarget::forCustomer(Person::query()->with('roles')->findOrFail($customer['person']), $job));
    $forJob = CompanyContext::run($a->id, fn () => RuleTarget::forCustomer(Person::query()->with('roles')->findOrFail($customer['person']))->forJob($job));

    expect([$target->personId, $target->jobId, $target->groups])->toBe([strtolower($customer['person']), strtolower($job), [PersonGroup::New]])
        ->and([$forJob->personId, $forJob->jobId, $forJob->roles, $forJob->groups])->toBe([$target->personId, $target->jobId, $target->roles, $target->groups]);
});
