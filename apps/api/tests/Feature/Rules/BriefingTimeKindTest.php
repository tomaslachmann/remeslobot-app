<?php

use App\Domain\Actions\Actor;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\BriefingTime\BriefingTimeKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RuleSource;
use App\Domain\Rules\RuleTarget;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Čas porad (`briefing_time`, #260 část a): dohoda je jediná pravda o čase ranní a večerní porady (orchestrátor
 * 21. 11. 2026, varianta A). Zapisuje se běžnou cestou dohod, jen řemeslník, jen pro celou firmu, s oběma časy.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Ozvi se v šest“ (ráno 06:00, večer 18:00) | platná dohoda firmy s oběma časy; porada čte 06:00 a 18:00 |
 * | věta volajícího jiná než časy | kanonickou větu složí kód z časů, věta volajícího se nečte (ADR 0032) |
 * | bez dohody | výchozí věta složená stejnou cestou, porada 07:00 a 18:00 |
 * | chybí čas, čas navíc, čas mimo H:i, 24:00, čas není text, ranní ne před večerním | `invalid_rule_params`, nic |
 * | uložená dohoda s poškozeným časem | čtení selže a zaloguje se, ne tichý výchozí čas |
 * | dohoda pro člověka | `scope_not_allowed` |
 * | druhá dohoda na firmu | `rule_conflict`, nahradit jde přes `supersedes` |
 * | systém | `tradesman_only` |
 */

it('„Ozvi se v šest“: platí ranní porada v 6:00 a večerní v 18:00', function () {
    $a = Companies::create('Hájek podlahy');

    $id = Rules::id(Rules::agree($a, 'briefing_time', 'company', null, 'Ozvi se v šest.', ['evening' => '18:00', 'morning' => '06:00']));
    $rule = Rules::inEffect($a, 'briefing_time', new RuleTarget) ?? throw new LogicException('Dohoda chybí.');

    expect($rule->versionId)->toBe($id)
        ->and($rule->params)->toEqual(['morning' => '06:00', 'evening' => '18:00'])
        ->and((string) BriefingTimeKind::time($rule, 'morning'))->toBe('06:00')
        ->and((string) BriefingTimeKind::time($rule, 'evening'))->toBe('18:00');
});

it('kanonickou větu složí kód z časů, věta volajícího se nečte', function () {
    $a = Companies::create('Hájek podlahy');

    $preview = CompanyContext::run($a->id, fn () => (new AgreeRule('briefing_time', 'company', null, 'Ozvi se v osm.', 'sentence', ['morning' => '06:30', 'evening' => '19:05']))->describe($a->id));
    Rules::agree($a, 'briefing_time', 'company', null, 'Ozvi se v osm.', ['morning' => '06:30', 'evening' => '19:05']);

    expect($preview['sentence'])->toBe('Poradu máme ráno v 6:30 a večer v 19:05.')
        ->and(Rules::inEffect($a, 'briefing_time', new RuleTarget)?->sentence)->toBe('Poradu máme ráno v 6:30 a večer v 19:05.');
});

it('bez dohody platí výchozí věta a porada v 7:00 a 18:00', function () {
    $a = Companies::create('Hájek podlahy');
    $rule = Rules::inEffect($a, 'briefing_time', new RuleTarget) ?? throw new LogicException('Výchozí věta chybí.');

    expect($rule->source)->toBe(RuleSource::Default)
        ->and($rule->sentence)->toBe('Poradu máme ráno v 7:00 a večer v 18:00.')
        ->and((string) BriefingTimeKind::time($rule, 'morning'))->toBe('07:00')
        ->and((string) BriefingTimeKind::time(RuleInEffect::fallback('briefing_time', 'x'), 'evening'))->toBe('18:00');
});

it('čas porad potřebuje oba časy jako H:i během dne', function (array $params) {
    $a = Companies::create('Hájek podlahy');

    expect(Rules::agree($a, 'briefing_time', 'company', null, 'Ozvi se v šest.', $params)->data['code'] ?? null)->toBe('invalid_rule_params')
        ->and(Rules::count($a))->toBe(0);
})->with([
    'chybí večer' => [['morning' => '06:00']],
    'čas navíc' => [['morning' => '06:00', 'evening' => '18:00', 'noon' => '12:00']],
    'bez nuly' => [['morning' => '6:00', 'evening' => '18:00']],
    'konec dne' => [['morning' => '06:00', 'evening' => '24:00']],
    'číslo' => [['morning' => 6, 'evening' => '18:00']],
    'ranní po večerní' => [['morning' => '20:00', 'evening' => '05:00']],
    'stejný čas' => [['morning' => '12:00', 'evening' => '12:00']],
]);

it('uložená dohoda s poškozeným časem čtení shodí a zaloguje, výchozí čas tiše nevrátí', function () {
    Log::spy();
    $broken = RuleInEffect::agreement('briefing_time', 'Poradu máme ráno v 6:00 a večer v 18:00.', ['morning' => 6, 'evening' => '18:00'], 'a1b2', 'company', 'c3d4', CarbonImmutable::now(), 'e5f6', RuleOrigin::Sentence, null);

    expect(fn () => BriefingTimeKind::time($broken, 'morning'))->toThrow(UnexpectedValueException::class);
    Log::shouldHaveReceived('error')->once();
});

it('čas porad platí jen pro celou firmu', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');

    expect(Rules::agree($a, 'briefing_time', 'person', $novak, 'Novákovi se ozvi v šest.', ['morning' => '06:00', 'evening' => '18:00'])->data['code'] ?? null)->toBe('scope_not_allowed');
});

it('druhý čas porad na firmu je konflikt; změní se nahrazením', function () {
    $a = Companies::create('Hájek podlahy');
    $old = Rules::id(Rules::agree($a, 'briefing_time', 'company', null, 'Ozvi se v šest.', ['morning' => '06:00', 'evening' => '18:00']));

    $conflict = Rules::agree($a, 'briefing_time', 'company', null, 'Večer až v sedm.', ['morning' => '06:00', 'evening' => '19:00']);
    $new = Rules::id(Rules::agree($a, 'briefing_time', 'company', null, 'Večer až v sedm.', ['morning' => '06:00', 'evening' => '19:00'], supersedes: $old));

    expect($conflict->data)->toMatchArray(['code' => 'rule_conflict', 'conflicting_rule_version_id' => $old])
        ->and(Rules::inEffect($a, 'briefing_time', new RuleTarget)?->versionId)->toBe($new);
});

it('čas porad potvrzuje jen řemeslník', function () {
    $a = Companies::create('Hájek podlahy');

    expect(Rules::agree($a, 'briefing_time', 'company', null, 'Ozvi se v šest.', ['morning' => '06:00', 'evening' => '18:00'], actor: Actor::system($a->id))->data['code'] ?? null)->toBe('tradesman_only');
});
