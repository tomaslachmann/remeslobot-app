<?php

use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Judgement;
use App\Domain\Rules\Authorization\Precision;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\Scopes\ScopeTypes;

/*
 * Skládání hlasů v `Authorization::decide` (ADR 0051, #2537) bez databáze: provedení je nejpřísnější, informování
 * nejhlasitější, a druh smí mluvit jen o jednom z nich. Hlasy nad skutečnými dohodami drží `AuthorizationTest`;
 * kdy přesnější dohoda přebije přísnější, drží `PrecisionTest`.
 *
 * | Hlasy | Provedení | Informování |
 * |---|---|---|
 * | žádný, úkon s oblastí | zeptá se | oznámení |
 * | jen informování „deník“, úkon s oblastí | zeptá se (o provedení nikdo nemluvil) | deník |
 * | povoleno + informování „deník“ a „potichu“ | povoleno | potichu (hlasitější) |
 * | „potichu“ a „oznámení“ v obou pořadích | | oznámení |
 * | povoleno, „zeptej se“, zákaz v každém pořadí | zákaz | |
 */

function foldVoice(?Execution $says, ?Inform $inform): Judge
{
    return new readonly class($says, $inform) implements Judge
    {
        public function __construct(private ?Execution $says, private ?Inform $inform) {}

        public function judge(Act $act): Judgement
        {
            return new Judgement(new Reason($this->says, RuleInEffect::fallback('test', 'Věta dohody.'), null), $this->inform);
        }
    };
}

/** @param  list<Judge>  $judges */
function foldAuthorization(array $judges): Authorization
{
    return new Authorization($judges, new Precision(new ScopeTypes([]), new TemplateAreas([])));
}

it('bez hlasu se úkon s oblastí zeptá a řemeslník se o něm dozví', function () {
    $decision = foldAuthorization([])->decide(Act::ofArea('appointments', null));

    expect([$decision->execution, $decision->inform, $decision->reasons])->toBe([Execution::RequireApproval, Inform::Alert, []]);
});

it('hlas jen o informování provedení nemění a je v důvodech', function () {
    $decision = foldAuthorization([foldVoice(null, Inform::Log)])->decide(Act::ofArea('appointments', null));

    expect([$decision->execution, $decision->inform])->toBe([Execution::RequireApproval, Inform::Log])
        ->and($decision->reasons)->toHaveCount(1)
        ->and($decision->reasons[0]->says)->toBeNull();
});

it('z více hlasů o informování platí hlasitější, v každém pořadí', function (array $informs, Inform $expected) {
    $judges = array_map(fn (?Inform $inform): Judge => foldVoice(Execution::Allow, $inform), $informs);

    expect(foldAuthorization($judges)->decide(Act::ofArea('appointments', null))->inform)->toBe($expected)
        ->and(foldAuthorization(array_reverse($judges))->decide(Act::ofArea('appointments', null))->inform)->toBe($expected);
})->with([
    'deník a potichu' => [[Inform::Log, Inform::Quiet], Inform::Quiet],
    'potichu a oznámení' => [[Inform::Quiet, Inform::Alert], Inform::Alert],
    'deník, nic, oznámení' => [[Inform::Log, null, Inform::Alert], Inform::Alert],
    'jen deník a hlas bez informování' => [[Inform::Log, null], Inform::Log],
]);

it('z více hlasů o provedení platí nejpřísnější, v každém pořadí', function (array $says, Execution $expected) {
    $judges = array_map(fn (?Execution $each): Judge => foldVoice($each, null), $says);

    expect(foldAuthorization($judges)->decide(Act::ofArea('appointments', null))->execution)->toBe($expected)
        ->and(foldAuthorization(array_reverse($judges))->decide(Act::ofArea('appointments', null))->execution)->toBe($expected);
})->with([
    'povoleno a zeptej se' => [[Execution::Allow, Execution::RequireApproval], Execution::RequireApproval],
    'zeptej se a zákaz' => [[Execution::RequireApproval, Execution::Deny], Execution::Deny],
    'povoleno, hlas bez provedení, zákaz' => [[Execution::Allow, null, Execution::Deny], Execution::Deny],
    'povoleno a hlas bez provedení' => [[Execution::Allow, null], Execution::Allow],
]);
