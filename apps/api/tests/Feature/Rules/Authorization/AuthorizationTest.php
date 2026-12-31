<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Domain\PriceList\Actions\ChangePriceListItemPrice;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\InAppointmentsArea;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Authorization\TypeAuthorization;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Jedno místo rozhodnutí dohod o úkonu (`Authorization::decide`, ADR 0051, #2537): dostane popis úkonu a vrátí
 * provedení, informování a dohody, které rozhodly. Tady se zkouší kontrakt nad dohodami v databázi; tazatele (bránu,
 * frontu, karty, oznámení) drží jejich vlastní testy a charakterizace z #2536.
 *
 * | Úkon | Dohody | Provedení | Informování | Důvody |
 * |---|---|---|---|---|
 * | úkon z brány o termínech | žádná | zeptá se | oznámení | žádné |
 * | úkon z brány o termínech | firma „jednej sama“ | povoleno | oznámení | dohoda firmy |
 * | zpráva, kterou Bára zahájila, o nabídce | firma „jednej sama“ | povoleno | oznámení | dohoda firmy |
 * | zpráva, kterou Bára zahájila, o nabídce | firma „jednej sama“ a „o zprávách, které píšeš sama, nedávej vědět“ | povoleno | jen deník | obě dohody |
 * | úkon z brány o termínech | firma „jednej sama“, Novák „zeptej se“ | zeptá se | oznámení | dohoda Nováka |
 * | úkon s podpisem o penězích | nepodepsaná dohoda „jednej sama“ | zeptá se | oznámení | žádné |
 * | zpráva, která už čeká (bez oblasti), o termínu (téma z kódu) | Novák: o penězích nepiš | povoleno: zákaz ji nedrží | | žádné |
 * | zahájená zpráva, téma označil model | Novák: o penězích nepiš | zakázáno | | zákaz Nováka |
 * | zahájená zpráva o nabídce | firma „jednej sama“ o nabídkách a „nedávej vědět“, Novák: nepiš | zeptá se: dohody se střetly | jen deník | zákaz i dohody firmy |
 * | zahájená zpráva o zakázce | zákaz na zakázce | zakázáno | | zákaz zakázky |
 * | zahájená zpráva kontaktní osobě | zákaz u kontaktní osoby | zakázáno | | zákaz s člověkem, kterému patří |
 * | odpověď zákazníkovi | Novák „odpovědi napřed ukaž“ | zeptá se | | dohoda Nováka |
 * | odpověď zákazníkovi | firma „odpovídej rovnou“ | povoleno | | dohoda firmy |
 * | odpověď zákazníkovi; zpráva, která už čeká | žádná | povoleno: úkon bez oblasti se na samostatnost neptá | | žádné |
 * | zahájená zpráva o nabídce | firma „zeptej se“ o nabídkách, Novák: nepiš | zeptá se: dohody se střetly | | zákaz i dohoda firmy |
 * | typ s podpisem, který povolení smí nahradit | nepodepsaná dohoda o jeho oblasti | brána nepovolí | | žádné |
 * | úkon z brány | Novák: nepiš, „odpovědi napřed ukaž“ | bez dohody: zákaz zpráv ani dohoda o odpovědích o něm nemluví | | žádné |
 */

function authorizationDecide(Company $company, Act $act): Decision
{
    return CompanyContext::run($company->id, fn (): Decision => app(Authorization::class)->decide($act));
}

/** @return list<array{?string, string, ?string}> co dohoda říká, její věta a člověk */
function authorizationReasons(Decision $decision): array
{
    return array_map(fn (Reason $reason): array => [$reason->says?->name, $reason->rule->sentence, Rules::person($reason)], $decision->reasons);
}

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->novak = People::create($this->company, 'Jan Novák', '+420601000001');
});

it('bez dohody se Bára zeptá a řemeslník se o úkonu dozví', function () {
    $decision = authorizationDecide($this->company, Rules::ofArea('appointments', $this->novak));

    expect([$decision->execution, $decision->inform, $decision->reasons])->toBe([Execution::RequireApproval, Inform::Alert, []])
        ->and($decision->allowed())->toBeFalse();
});

it('úkon z brány povolí dohoda o samostatnosti a jmenuje se v důvodech; řemeslník se o něm dozví', function () {
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);

    $decision = authorizationDecide($this->company, Rules::ofArea('appointments', $this->novak));

    expect([$decision->execution, $decision->inform])->toBe([Execution::Allow, Inform::Alert])
        ->and(authorizationReasons($decision))->toBe([['Allow', 'Ve věcech o termínech jednej sama.', $this->novak]]);
});

it('samostatnost o informování nemluví: zprávu, kterou Bára zahájila sama, ztiší jen dohoda o komunikaci', function (?string $mode, Inform $inform) {
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']);
    if ($mode !== null) {
        Rules::agree($this->company, 'notify', 'company', null, Rules::COMPOSED, ['mode' => $mode, 'about' => 'quote_follow_ups', 'initiated_only' => true]);
    }

    $decision = authorizationDecide($this->company, Rules::initiatedMessage('quote_follow_ups', null, false, $this->novak));

    expect([$decision->execution, $decision->inform])->toBe([Execution::Allow, $inform])
        ->and(array_column(authorizationReasons($decision), 0))->toBe($mode === null ? ['Allow'] : ['Allow', null]);
})->with(['jen „jednej sama“' => [null, Inform::Alert], 'k tomu „o zprávách, které píšeš sama, nedávej vědět“' => ['log', Inform::Log]]);

it('konkrétnější „zeptej se“ u člověka přebije povolení firmy a důvod jmenuje jeho dohodu', function () {
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'ask', 'area' => 'appointments']);
    $other = People::create($this->company, 'Petr Dvořák', '+420601000002');

    $decision = authorizationDecide($this->company, Rules::ofArea('appointments', $this->novak));

    expect($decision->execution)->toBe(Execution::RequireApproval)
        ->and(authorizationReasons($decision))->toBe([['RequireApproval', 'Ve věcech o termínech se nejdřív zeptej.', $this->novak], ['Allow', 'Ve věcech o termínech jednej sama.', $this->novak]])
        ->and(array_map(fn (Reason $reason): bool => $reason->overruled, $decision->reasons))->toBe([false, true])
        ->and($decision->reason(Execution::RequireApproval)?->rule->scopeType)->toBe('person')
        ->and(authorizationDecide($this->company, Rules::ofArea('appointments', $other))->allowed())->toBeTrue();
});

it('úkon s podpisem nepovolí dohoda, kterou řemeslník nepodepsal', function () {
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);

    expect(authorizationDecide($this->company, Rules::ofArea('appointments', $this->novak, needsSignedAgreement: true)))->toEqual(Decision::withoutAgreement())
        ->and(authorizationDecide($this->company, Rules::ofArea('appointments', $this->novak))->allowed())->toBeTrue();
});

it('brána: úkon s podpisem, který povolení smí nahradit, pustí jen podepsaná dohoda; bez firmy a bez oblasti nic', function () {
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);
    $signed = new class implements GrantReplacesSignature, InAppointmentsArea
    {
        public function handle(ActionContext $context): array
        {
            return [];
        }

        public function signedMessage(Actor $actor): string
        {
            return '';
        }
    };
    $gate = app(TypeAuthorization::class);
    $assistant = Actor::assistant($this->company->id);
    $targets = [new Target(Person::ref($this->novak), Relation::Subject)];

    expect($gate->granted($assistant, HoldAppointment::class, $targets))->toBeTrue()
        ->and($gate->granted($assistant, $signed::class, $targets))->toBeFalse()
        ->and($gate->decide($assistant, $signed::class, $targets))->toEqual(Decision::withoutAgreement())
        ->and($gate->granted(Actor::user((string) Str::uuid7()), HoldAppointment::class, $targets))->toBeFalse()
        ->and($gate->granted($assistant, ChangePriceListItemPrice::class, $targets))->toBeFalse();
});

it('zákaz „nikdy nezahajuj“ zakáže zahájenou zprávu svého tématu; téma, které označil model, drží každý zákaz', function (?string $topic, bool $trusted, bool $denied) {
    Rules::agree($this->company, 'never_initiate', 'person', $this->novak, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);

    $decision = authorizationDecide($this->company, Rules::initiatedMessage(null, $topic, $trusted, $this->novak));

    expect($decision->execution)->toBe($denied ? Execution::Deny : Execution::Allow)
        ->and(authorizationReasons($decision))->toBe($denied ? [['Deny', 'Sama nezahajuj zprávy o penězích.', $this->novak]] : []);
})->with([
    'termín, téma z kódu' => ['appointments', true, false],
    'peníze, téma z kódu' => ['money', true, true],
    'termín, téma označil model' => ['appointments', false, true],
    'bez tématu' => [null, false, true],
]);

// Zakladatel 28. 12. 2026: „…při těhle případech se bára zeptá a my budeme mít nějaké “super” pravidlo na tyto případy mixu“.
it('zákaz u člověka a povolení firmy o užší oblasti se střetnou: Bára se zeptá a důvody jmenují obě dohody', function () {
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']);
    Rules::agree($this->company, 'notify', 'company', null, Rules::COMPOSED, ['mode' => 'log', 'about' => 'quote_follow_ups', 'initiated_only' => true]);
    Rules::agree($this->company, 'never_initiate', 'person', $this->novak, Rules::COMPOSED, ['forbids' => true]);

    $decision = authorizationDecide($this->company, Rules::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, $this->novak));

    expect([$decision->execution, $decision->inform])->toBe([Execution::RequireApproval, Inform::Log])
        ->and(array_column(authorizationReasons($decision), 0))->toBe(['Deny', 'Allow', null])
        ->and(array_map(fn (Reason $reason): bool => $reason->conflicts, $decision->reasons))->toBe([true, true, false])
        ->and($decision->reason(Execution::Deny)?->rule->kind)->toBe('never_initiate')
        ->and($decision->reason(Execution::Allow)?->rule->kind)->toBe('autonomy');
});

it('zákaz u člověka a „zeptej se“ firmy o užší oblasti se střetnou: Bára se zeptá', function () {
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'quote_follow_ups']);
    Rules::agree($this->company, 'never_initiate', 'person', $this->novak, Rules::COMPOSED, ['forbids' => true]);
    $other = People::create($this->company, 'Petr Dvořák', '+420601000002');

    $decision = authorizationDecide($this->company, Rules::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, $this->novak));

    expect($decision->execution)->toBe(Execution::RequireApproval)
        ->and(array_column(authorizationReasons($decision), 0))->toBe(['Deny', 'RequireApproval'])
        ->and($decision->denial())->toBeNull()
        ->and(authorizationDecide($this->company, Rules::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, $other))->execution)->toBe(Execution::RequireApproval);
});

it('úkon bez oblasti, o kterém žádná dohoda nemluví, smí proběhnout: odpověď zákazníkovi i zpráva, která už čeká', function () {
    $reply = authorizationDecide($this->company, Rules::reply($this->novak));
    $queued = authorizationDecide($this->company, Rules::initiatedMessage(null, 'appointments', true, $this->novak));

    expect([$reply->execution, $reply->reasons])->toBe([Execution::Allow, []])
        ->and([$queued->execution, $queued->reasons])->toBe([Execution::Allow, []])
        ->and(authorizationDecide($this->company, Rules::initiatedMessage('appointments', 'appointments', true, $this->novak))->execution)->toBe(Execution::RequireApproval);
});

it('zákaz na zakázce drží zahájenou zprávu o ní, zprávu bez zakázky ne', function () {
    $job = Jobs::create($this->company, $this->novak);
    Rules::agree($this->company, 'never_initiate', 'job', $job, Rules::COMPOSED, ['forbids' => true]);

    expect(authorizationDecide($this->company, Rules::initiatedMessage(null, 'appointments', true, $this->novak, jobId: $job))->reason(Execution::Deny)?->rule->scopeType)->toBe('job')
        ->and(authorizationDecide($this->company, Rules::initiatedMessage(null, 'appointments', true, $this->novak))->reasons)->toBe([]);
});

it('zákaz u dalšího dotčeného člověka zprávu zakáže a důvod říká, komu patří', function () {
    $contact = People::create($this->company, 'Eva Nováková', '+420601000003');
    Rules::agree($this->company, 'never_initiate', 'person', $contact, Rules::COMPOSED, ['forbids' => true]);

    $decision = authorizationDecide($this->company, Rules::initiatedMessage(null, 'appointments', true, $this->novak, [$contact]));
    $alone = authorizationDecide($this->company, Rules::initiatedMessage(null, 'appointments', true, $this->novak));

    Rules::agree($this->company, 'never_initiate', 'person', $this->novak, Rules::COMPOSED, ['forbids' => true]);

    expect($decision->execution)->toBe(Execution::Deny)
        ->and($decision->reason(Execution::Deny)?->target->scopesOf('person')[0])->toBe($contact)
        // Zákaz mají oba: důvod patří příjemci, který je v pořadí úkonu první.
        ->and(authorizationDecide($this->company, Rules::initiatedMessage(null, 'appointments', true, $this->novak, [$contact]))->reason(Execution::Deny)?->target->scopesOf('person')[0])->toBe($contact)
        ->and($alone->reasons)->toBe([]);
});

it('odpověď zákazníkovi chce řemeslník nejdřív vidět jen podle dohody o odpovědích, která na něj platí', function () {
    Rules::agree($this->company, 'customer_replies', 'company', null, Rules::COMPOSED, ['show_first' => false]);
    Rules::agree($this->company, 'customer_replies', 'person', $this->novak, Rules::COMPOSED, ['show_first' => true]);
    $other = People::create($this->company, 'Petr Dvořák', '+420601000002');

    $shown = authorizationDecide($this->company, Rules::reply($this->novak));
    $straight = authorizationDecide($this->company, Rules::reply($other));

    expect($shown->execution)->toBe(Execution::RequireApproval)
        ->and($shown->reason(Execution::RequireApproval)?->target->scopesOf('person')[0])->toBe($this->novak)
        ->and($shown->reason(Execution::RequireApproval)?->rule->kind)->toBe('customer_replies')
        ->and($straight->execution)->toBe(Execution::Allow)
        ->and(authorizationReasons($straight))->toBe([['Allow', $straight->reasons[0]->rule->sentence, $other]])
        ->and($straight->reasons[0]->rule->scopeType)->toBe('company')
        ->and(authorizationDecide($this->company, Rules::reply($other, [$this->novak]))->reason(Execution::RequireApproval)?->target->scopesOf('person')[0])->toBe($this->novak)
        // „Rovnou“ u příjemce nepřebije „napřed ukaž“ u zákazníka.
        ->and(authorizationDecide($this->company, Rules::reply($this->novak, [$other]))->reason(Execution::RequireApproval)?->target->scopesOf('person')[0])->toBe($this->novak)
        ->and(authorizationDecide($this->company, Rules::reply($this->novak, [$other]))->execution)->toBe(Execution::RequireApproval)
        ->and(authorizationDecide($this->company, Rules::reply(null))->execution)->toBe(Execution::Allow);
});

it('každý druh mluví jen o svém úkonu: zákaz zpráv ani dohoda o odpovědích nerozhodují o úkonu z brány', function () {
    Rules::agree($this->company, 'never_initiate', 'person', $this->novak, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($this->company, 'customer_replies', 'person', $this->novak, Rules::COMPOSED, ['show_first' => true]);
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);

    expect(array_column(authorizationReasons(authorizationDecide($this->company, Rules::ofArea('appointments', $this->novak))), 0))->toBe(['Allow'])
        ->and(array_column(authorizationReasons(authorizationDecide($this->company, Rules::reply($this->novak))), 0))->toBe(['RequireApproval'])
        ->and(array_column(authorizationReasons(authorizationDecide($this->company, Rules::initiatedMessage(null, null, false, $this->novak))), 0))->toBe(['Deny']);
});
