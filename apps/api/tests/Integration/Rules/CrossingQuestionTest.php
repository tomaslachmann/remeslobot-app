<?php

use App\Domain\Proposals\Types\Approval\Agreements\CrossingQuestion;
use App\Domain\Rules\Authorization\Crossing;
use App\Domain\Rules\Kinds\AskedInQuestion;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Preview\PreviewedCrossing;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;

/*
 * Otázka, co má platit, když si dvě dohody odporují (#2538): zakladatel 31. 12. 2026 „Bára by měla vysvětlit konkrétní
 * situaci“. Věta je pro každou dvojici druhů, oblastí a rozsahů a řemeslník z ní pozná, čeho se odpověď týká.
 */

uses(CleanDatabase::class);

const QUESTION_ACT = ['autonomy', 'level', 'act'];
const QUESTION_ASK = ['autonomy', 'level', 'ask'];
const QUESTION_BAN = ['never_initiate', 'forbids', true];
const QUESTION_LIFT = ['never_initiate', 'forbids', false];

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->novak = People::create($this->company, 'Jan Novák', '+420601000001');
    /** Dohoda `[druh, parametr, hodnota]` v oblasti a na rozsahu; `$card` = z karty, na které se řemeslník právě rozhoduje. */
    $this->rule = fn (array $says, ?string $area, bool $card, ?string $person = null): RuleInEffect => RuleInEffect::agreement(
        $says[0], 'Věta.', [$says[1] => $says[2], ...($area === null ? [] : ['topic' => $area])], (string) Str::uuid7(),
        $person === null ? CompanyScopeType::NAME : 'person', $person ?? $this->company->id, CarbonImmutable::now(), (string) Str::uuid7(), RuleOrigin::Sentence, $card ? 'karta' : null, false, [],
    );
    /** Otázka na nové povolení proti zákazu nebo „zeptej se“; `$newHolds` = nová je ta, která drží. */
    $this->ask = fn (RuleInEffect $allows, RuleInEffect $holds, bool $newHolds = false): string => CompanyContext::run($this->company->id, fn (): string => app(CrossingQuestion::class)->of(
        new PreviewedCrossing(['0', '1'], $newHolds ? [$holds, $allows] : [$allows, $holds], new Crossing($allows, $holds), null)));
});

it('otázka řekne obě dohody a čeho se odpověď týká', function (array $allows, array $holds, bool $newHolds, string $question) {
    [$one, $other] = array_map(fn (array $rule): RuleInEffect => ($this->rule)($rule[0], $rule[1], $rule[2], ($rule[3] ?? false) ? $this->novak : null), [$allows, $holds]);

    expect(($this->ask)($one, $other, $newHolds))->toBe($question);
})->with([
    'vzor zakladatele: užší povolení proti platnému zákazu' => [[QUESTION_ACT, 'quote_follow_ups', true], [QUESTION_BAN, null, false], false,
        'Chceš, abych nabídky připomínala sama. Máme ale domluveno, že zákazníkům sama nepíšu. Mám u připomínek nabídek udělat výjimku?'],
    'vzor zakladatele: obojí na téže kartě' => [[QUESTION_ACT, 'money', true], [QUESTION_BAN, 'money', true], false,
        'Chceš, abych peníze vyřizovala sama, ale zároveň zákazníkům o penězích sama nepsala. Mám zprávy o penězích posílat sama, nebo se tě před odesláním zeptat?'],
    'širší povolení u člověka proti užšímu „zeptej se“: ne výjimka, nebylo by jasné z čeho' => [[QUESTION_ACT, null, true, true], [QUESTION_ASK, 'money', false], false,
        'Chceš, abych ve všem jednala sama. Platí pro: Jan Novák, +420 601 000 001. Máme ale domluveno, že se tě u peněz nejdřív zeptám. Mám u peněz jednat sama, nebo se ptát dál?'],
    'nový zákaz proti platnému povolení' => [[QUESTION_ACT, 'quote_follow_ups', false], [QUESTION_BAN, null, true], true,
        'Chceš, abych zákazníkům sama nepsala. Máme ale domluveno, že nabídky připomínám sama. Mám u připomínek nabídek jednat sama, nebo se ptát dál?'],
    'zákaz drží jen zprávy, ne všechno v oblasti' => [[QUESTION_ACT, null, true, true], [QUESTION_BAN, 'appointments', false], false,
        'Chceš, abych ve všem jednala sama. Platí pro: Jan Novák, +420 601 000 001. Máme ale domluveno, že zákazníkům o termínech sama nepíšu. Mám u zpráv o termínech jednat sama, nebo se ptát dál?'],
    'téma vlastních slov: týká se ho, ne všech zpráv' => [[QUESTION_ACT, 'messages', true], [QUESTION_ASK, 'money', false], false,
        'Chceš, abych běžné zprávy zákazníkům psala sama. Máme ale domluveno, že se tě u peněz nejdřív zeptám. Mám u peněz jednat sama, nebo se ptát dál?'],
    'na téže kartě pro někoho jiného' => [[QUESTION_ACT, null, true, true], [QUESTION_BAN, 'money', true], false,
        'Chceš, abych ve všem jednala sama. Platí pro: Jan Novák, +420 601 000 001. Zároveň chceš, abych zákazníkům o penězích sama nepsala. Mám zprávy o penězích posílat sama, nebo se tě před odesláním zeptat?'],
]);

it('ve střetu uvnitř karty otázka řekne, co má Bára posílat', function (?string $area, string $sends) {
    $question = ($this->ask)(($this->rule)(QUESTION_ACT, $area, true), ($this->rule)(QUESTION_BAN, $area, true));

    expect($question)->toEndWith(" Mám {$sends} posílat sama, nebo se tě před odesláním zeptat?");
})->with([
    [null, 'zprávy zákazníkům'], ['appointments', 'zprávy o termínech'], ['money', 'zprávy o penězích'], ['papers', 'zprávy o dokumentech'],
    ['messages', 'běžné zprávy'], ['message_receipts', 'potvrzení přijetí zpráv'], ['quote_follow_ups', 'připomínky nabídek'],
    ['accountant_pack', 'zprávy s podklady pro účetní'], ['invoice_facts', 'částku, splatnost a položky faktury'],
]);

it('každá dvojice druhů a oblastí má celou větu bez nedosazené značky', function () {
    $areas = [null, ...app(MessageAreas::class)->names()];
    foreach ([[QUESTION_ACT, QUESTION_ASK], [QUESTION_ACT, QUESTION_BAN], [QUESTION_LIFT, QUESTION_BAN]] as [$allows, $holds]) {
        foreach ($areas as $one) {
            foreach ($areas as $other) {
                foreach ([[true, false, false], [false, true, true], ...($holds === QUESTION_BAN ? [[true, true, false]] : [])] as [$cardAllows, $cardHolds, $newHolds]) {
                    $question = ($this->ask)(($this->rule)($allows, $one, $cardAllows), ($this->rule)($holds, $other, $cardHolds), $newHolds);
                    expect($question)->toStartWith('Chceš, abych ')->toEndWith('?')->not->toMatch('/[{}%]|  /')
                        ->not->toContain('kříží', 'střet');
                }
            }
        }
    }
});

it('druh, jehož dohoda se s jinou může křížit, umí říct svůj kousek otázky', function () {
    // Povolují a drží jen tyhle dva; ostatní druhy o provedení úkonu, který Bára začíná sama, nerozhodují.
    expect(array_map(fn (RuleKind $kind): string => $kind->name(), array_filter(app(RuleKinds::class)->all(), fn (RuleKind $kind): bool => $kind instanceof AskedInQuestion)))->toEqualCanonicalizing(['autonomy', 'never_initiate']);
});
