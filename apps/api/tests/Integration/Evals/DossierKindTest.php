<?php

use App\Domain\Evals\Cases\CaseLoader;
use App\Domain\Evals\EvalsServiceProvider;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use Illuminate\Support\Facades\File;
use Tests\Support\Evals\TestDirectories;

/*
 * Druh eval případu `dossier` (#228): případ se při načtení ověří dřív, než se zavolá model. Jak běží s fake
 * modelem, je v `DossierCasesTest`.
 */

function dossierCase(string $body): string
{
    $dir = TestDirectories::unique('eval-cases');
    File::ensureDirectoryExists($dir);
    File::put("{$dir}/case.yaml", "id: dossier-test\nkind: dossier\ncompany: Hájek podlahy\n{$body}");

    return $dir;
}

const DOSSIER_FIXTURES = "fixtures:\n  member: {name: Petr Hájek}\n  messages:\n    - {channel: sms, from: '+420777123456', body: 'Dobrý den.'}\n";

it('případ nese jméno druhu `dossier`', function () {
    $cases = app(CaseLoader::class)->load(base_path('evals/cases'), ['dossier-nothing-open']);

    expect($cases[0]->kind())->toBe('dossier');
});

it('případ bez podnětu se při načtení odmítne', function () {
    $dir = dossierCase(DOSSIER_FIXTURES."decision:\n  one_of: [{tool: stay_silent}]\n");

    expect(fn () => app(CaseLoader::class)->load($dir))->toThrow(InvalidArgumentException::class, 'podnět');
    File::deleteDirectory($dir);
});

it('případ bez přijatelného rozhodnutí se při načtení odmítne', function () {
    $dir = dossierCase(DOSSIER_FIXTURES."  cue: true\ndecision:\n  one_of: []\n");

    expect(fn () => app(CaseLoader::class)->load($dir))->toThrow(InvalidArgumentException::class);
    File::deleteDirectory($dir);
});

it('podnět se seeduje jako poslední, nad hotovou složkou', function () {
    $names = array_map(fn (Fixture $fixture) => $fixture->name(), iterator_to_array(app()->tagged(EvalsServiceProvider::FIXTURES), false));

    expect(end($names))->toBe('cue');
});

it('rozhodnutá karta patří místnosti případu: jinou místnost seed odmítne při načtení', function () {
    $dir = dossierCase(DOSSIER_FIXTURES."  decided:\n    - proposal: {type: notice, room: '+420602111222', payload: {text: Zaplaceno.}}\n      answer: {decision: decline}\n  cue: true\ndecision:\n  one_of: [{tool: stay_silent}]\n");

    expect(fn () => app(CaseLoader::class)->load($dir))->toThrow(InvalidArgumentException::class, 'fixtures.decided.proposal');
    File::deleteDirectory($dir);
});

it('vrácená zpráva bez textu se při načtení odmítne', function () {
    $dir = dossierCase(DOSSIER_FIXTURES."  returned:\n    - {card: 'Poslat připomenutí?'}\n  cue: true\ndecision:\n  one_of: [{tool: stay_silent}]\n");

    expect(fn () => app(CaseLoader::class)->load($dir))->toThrow(InvalidArgumentException::class, 'fixtures.returned.text');
    File::deleteDirectory($dir);
});
