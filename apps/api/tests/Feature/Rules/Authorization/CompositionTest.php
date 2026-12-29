<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Targets\Certainty;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Rules\Authorization\Consent;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Reason;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Jak `Authorization::decide` skládá hlasy dohod mezi cíli úkonu a druhy dohod (ADR 0051, #2537). Rozhodnutí
 * zakladatele z #2561 a #2566, která tu platí:
 * - „Nemá to být přísnější, ale přesnější. Tzn pravidlo na člověka přebije generické pravidlo na lidi“
 * - k zákazu firmy proti povolení u člověka: „Přesnější vyhraje i tady“
 * - k „ve všem se ptej“ a „zprávy piš sama“ u zprávy o penězích: „Zprávy piš sama (Recommended)“
 *
 * | Úkon | Dohody | Rozhodnutí |
 * |---|---|---|
 * | zpráva Novákovi | firma: nepiš; Novák: zprávy piš sama | povoleno, zákaz firmy přebit; jinému zákazníkovi zakázáno |
 * | vlastní text, téma označil model | firma: o penězích nepiš; Novák: zprávy piš sama | zakázáno: nejistý zákaz se nepřebíjí |
 * | zpráva bez určené zakázky | povolení jen na zakázce | zeptá se: možná zakázka povolení nedává |
 * | zpráva bez určené zakázky | firma: piš sama; zakázka: zeptej se | zeptá se; o jiné zakázce povoleno |
 * | zpráva, kterou člen pustil jako výjimku | Novák: nepiš | zákaz ji nedrží |
 * | zpráva kontaktní osobě ve věci Nováka | Novák: piš sama | zeptá se: povolení nepokrývá všechny cíle |
 * | zpráva o zakázce, která mezitím patří jinému | zákaz u původního i nového zákazníka | zakázáno oběma |
 * | zpráva o zakázce Nováka | Novák: nepiš | jeden cíl, jeden důvod |
 * | zpráva sloučenému člověku bez zakázky | zákaz na zakázce výsledného člověka | zakázáno |
 * | vlastní text o penězích | firma: ve všem se ptej; zprávy piš sama | povoleno |
 * | vlastní text o penězích | firma: ve všem jednej sama; u peněz se ptej | zeptá se |
 * | podržení termínu na zakázce | Novák: termíny sama; zakázka: zeptej se | zeptá se; na jiné zakázce povoleno |
 */

/** @return list<array{?string, ?string, bool, bool}> co dohoda říká, typ jejího rozsahu, jestli je přebitá a jestli mluví o možném cíli */
function compositionReasons(Decision $decision): array
{
    return array_map(fn (Reason $reason): array => [$reason->says?->name, $reason->rule->scopeType, $reason->overruled, $reason->target->possible], $decision->reasons);
}

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->novak = People::create($this->company, 'Jan Novák', '+420601000001');
    $this->decide = fn (...$message): Decision => Rules::decide($this->company, Rules::initiatedMessage(...$message));
});

it('přesnější dohoda vyhraje i nad zákazem: povolení u člověka přebije zákaz firmy, jinému zákazníkovi Bára nenapíše', function () {
    $other = People::create($this->company, 'Petr Dvořák', '+420601000002');
    Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);

    $novak = ($this->decide)('messages', null, false, $this->novak);

    expect($novak->execution)->toBe(Execution::Allow)
        ->and(compositionReasons($novak))->toBe([['Deny', 'company', true, false], ['Allow', 'person', false, false]])
        ->and($novak->denial())->toBeNull()
        ->and(($this->decide)('messages', null, false, $other)->execution)->toBe(Execution::Deny);
});

it('zákaz, který o zprávě mluví jen přes téma označené modelem, přesnější povolení nepřebije', function () {
    Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);

    $marked = ($this->decide)('messages', 'appointments', false, $this->novak);

    expect($marked->execution)->toBe(Execution::Deny)
        ->and(compositionReasons($marked))->toBe([['Deny', 'company', false, false], ['Allow', 'person', false, false]])
        // Téma z kódu je jisté: zákaz o penězích o zprávě o termínu nemluví.
        ->and(($this->decide)('messages', 'appointments', true, $this->novak)->execution)->toBe(Execution::Allow);
});

it('povolení připomínat nabídky nedokazuje, že vlastní text je o nabídce: zákaz o penězích ho drží, šablonu připomenutí ne', function () {
    Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']);
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']);

    expect(($this->decide)('quote_follow_ups', 'quote_follow_ups', true, $this->novak)->execution)->toBe(Execution::Allow);

    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);

    expect(($this->decide)('messages', 'quote_follow_ups', false, $this->novak)->execution)->toBe(Execution::Deny);
});

it('možná zakázka smí jen zpřísnit: její povolení se nepoužije, její „zeptej se“ zprávu podrží', function () {
    $bathroom = Jobs::create($this->company, $this->novak, 'Koupelna');
    $kitchen = Jobs::create($this->company, $this->novak, 'Kuchyň');
    Rules::written($this->company, 'autonomy', 'job', $bathroom, ['level' => 'act', 'topic' => 'messages']);

    $permitted = ($this->decide)('messages', null, false, $this->novak, certainty: Certainty::Within);

    expect([$permitted->execution, $permitted->reasons])->toBe([Execution::RequireApproval, []])
        ->and(($this->decide)('messages', null, false, $this->novak, jobId: $bathroom)->execution)->toBe(Execution::Allow);

    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    Rules::written($this->company, 'autonomy', 'job', $kitchen, ['level' => 'ask', 'topic' => 'messages']);

    $asked = ($this->decide)('messages', null, false, $this->novak, certainty: Certainty::Within);

    expect($asked->execution)->toBe(Execution::RequireApproval)
        ->and(compositionReasons($asked))->toBe([['Allow', 'company', false, false], ['RequireApproval', 'job', false, true]])
        ->and(($this->decide)('messages', null, false, $this->novak, jobId: $bathroom)->execution)->toBe(Execution::Allow)
        ->and(($this->decide)('messages', null, false, $this->novak, jobId: $kitchen)->execution)->toBe(Execution::RequireApproval)
        // Zpráva, o které se ví, že se žádné zakázky netýká, se na zakázky neptá.
        ->and(($this->decide)('messages', null, false, $this->novak)->execution)->toBe(Execution::Allow);
});

it('možná zakázka zpřísní jen dohodou na sobě: zákaz firmy, který u zákazníka přebilo jeho povolení, se přes ni nevrátí', function () {
    Rules::written($this->company, 'autonomy', 'job', Jobs::create($this->company, $this->novak, 'Koupelna'), ['level' => 'act', 'topic' => 'messages']);
    Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);

    expect(($this->decide)('messages', null, false, $this->novak, certainty: Certainty::Within)->execution)->toBe(Execution::Allow);
});

it('zprávu, kterou člen pustil jako výjimku, jeho zákaz nedrží; původcem zůstává Bára a dohoda platí dál', function () {
    Rules::agree($this->company, 'never_initiate', 'person', $this->novak, Rules::COMPOSED, ['forbids' => true]);

    $released = ($this->decide)(null, null, false, $this->novak, consent: Consent::MemberException);

    expect($released->execution)->toBe(Execution::Allow)
        ->and(compositionReasons($released))->toBe([['Deny', 'person', true, false]])
        ->and(($this->decide)(null, null, false, $this->novak)->execution)->toBe(Execution::Deny);
});

it('mezi cíli platí přísnější: povolení, které nepokrývá všechny cíle úkonu, nestačí', function () {
    $contact = People::create($this->company, 'Eva Nováková', '+420601000003');
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);

    expect(($this->decide)('messages', null, false, $this->novak)->execution)->toBe(Execution::Allow)
        ->and(($this->decide)('messages', null, false, $this->novak, [$contact])->execution)->toBe(Execution::RequireApproval);

    Rules::agree($this->company, 'never_initiate', 'person', $contact, Rules::COMPOSED, ['forbids' => true]);

    expect(($this->decide)('messages', null, false, $this->novak, [$contact])->denial()?->target->target->entity->id)->toBe($contact);
});

it('přesnější dohoda přebíjí jen u svého cíle: povolení u zákazníka nepřebije zákaz firmy pro kontaktní osobu', function () {
    $contact = People::create($this->company, 'Eva Nováková', '+420601000003');
    Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);

    $both = ($this->decide)('messages', null, false, $this->novak, [$contact]);

    expect($both->execution)->toBe(Execution::Deny)
        ->and($both->denial()?->target->target->entity->id)->toBe($contact);
});

it('zakázka patří ke svému zákazníkovi: jeho dohoda o ní rozhoduje jedním cílem; zakázku jiného zákazníka drží dohody obou', function () {
    $svoboda = People::create($this->company, 'Petr Svoboda', '+420601000004');
    $own = Jobs::create($this->company, $this->novak, 'Koupelna');
    $foreign = Jobs::create($this->company, $svoboda, 'Garáž');
    Rules::agree($this->company, 'never_initiate', 'person', $this->novak, Rules::COMPOSED, ['forbids' => true]);

    $aboutOwn = ($this->decide)(null, 'appointments', true, $this->novak, jobId: $own);
    $aboutForeign = ($this->decide)(null, 'appointments', true, $this->novak, jobId: $foreign);

    expect(compositionReasons($aboutOwn))->toBe([['Deny', 'person', false, false]])
        ->and($aboutOwn->denial()?->target->target->entity->type)->toBe('job')
        ->and($aboutForeign->execution)->toBe(Execution::Deny)
        ->and(Rules::person($aboutForeign->denial()))->toBe($this->novak);

    Rules::agree($this->company, 'never_initiate', 'person', $svoboda, Rules::COMPOSED, ['forbids' => true]);

    expect(array_map(Rules::person(...), ($this->decide)(null, 'appointments', true, $this->novak, jobId: $foreign)->reasons))->toBe([$this->novak, $svoboda]);
});

it('možné zakázky se hledají u člověka, do kterého byl příjemce sloučen', function () {
    $duplicate = People::create($this->company, 'J. Novák', '+420601000005');
    Rules::agree($this->company, 'never_initiate', 'job', Jobs::create($this->company, $this->novak, 'Koupelna'), Rules::COMPOSED, ['forbids' => true]);
    People::merge($this->company, $duplicate, $this->novak);

    $decision = ($this->decide)('messages', null, false, $duplicate, certainty: Certainty::Within);

    expect([$decision->execution, $decision->denial()?->target->possible])->toBe([Execution::Deny, true]);
});

it('dohoda „ve všem“ je jen obecnější než dohoda o oblasti úkonu; dohoda o tématu, které se s oblastí kříží, platí přísnější', function () {
    Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask']);
    $messages = Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']));

    $aboutMoney = ($this->decide)('messages', 'money', false, $this->novak);

    expect($aboutMoney->execution)->toBe(Execution::Allow)
        ->and($aboutMoney->reason(Execution::Allow)?->rule->versionId)->toBe($messages);

    $other = Companies::create('Svoboda stavby');
    $customer = People::create($other, 'Jan Novák', '+420601000001');
    Rules::agree($other, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act']);
    Rules::agree($other, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money']);

    expect(Rules::decide($other, Rules::initiatedMessage('messages', 'money', false, $customer))->execution)->toBe(Execution::RequireApproval)
        ->and(Rules::decide($other, Rules::initiatedMessage('messages', 'appointments', false, $customer))->execution)->toBe(Execution::Allow);
});

it('akce, která své cíle říká sama: podržení termínu se řídí dohodami své zakázky a přes ni jejího zákazníka', function () {
    $svoboda = People::create($this->company, 'Petr Svoboda', '+420601000004');
    $bathroom = Jobs::create($this->company, $this->novak, 'Koupelna');
    $kitchen = Jobs::create($this->company, $this->novak, 'Kuchyň');
    $garage = Jobs::create($this->company, $svoboda, 'Garáž');
    Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']);
    Rules::written($this->company, 'autonomy', 'job', $kitchen, ['level' => 'ask', 'topic' => 'appointments']);
    $granted = fn (string $job): bool => app(RiskPolicy::class)->decideAction(Actor::assistant($this->company->id), new HoldAppointment($job, (string) Str::uuid7(), AppointmentKind::Survey, []))->granted;

    expect([$granted($bathroom), $granted($kitchen), $granted($garage), $granted((string) Str::uuid7())])->toBe([true, false, false, false]);
});
