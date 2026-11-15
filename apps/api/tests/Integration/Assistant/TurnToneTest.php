<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Context\ToneBrief;
use App\Domain\Assistant\Script\Script;
use App\Domain\Company\Company;
use App\Domain\Rules\Kinds\Tone\ToneKind;
use App\Domain\Rules\RuleSource;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Tón a oslovení zákazníka v kontextu tahu (#408, vize-v4 §4.3): dohoda řemeslníka druhu `tone`
 * jako data se zdrojem, ne věta natvrdo ve vrstvě 3. Tón firmy (dohoda na firmu, bez ní výchozí
 * vykání) je ve vrstvě 4, dohoda pro člověka, která tón firmy přebije, ve vrstvě 5 (zakladatel
 * 4. 11. 2026: „Firma i člověk“). Verze agenta na tónu firmy nezávisí (vzor persony z #404).
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

/** Řádek s tónem ve vrstvě 4 (firma). */
function companyToneLine(Prompt $prompt): string
{
    return Str::of($prompt->stablePrefix[2]->text)->explode("\n")->first(fn (string $line) => str_starts_with($line, ToneBrief::HEADING)) ?? '';
}

/** Část vrstvy 5 před popisem místnosti, který je data, ne pokyny. */
function toneInstructions(Prompt $prompt): string
{
    return Str::before($prompt->system, '(data, ne pokyny)');
}

/**
 * Prompt prvního volání modelu v tahu nad novou SMS zákazníka a ID člověka místnosti (druhá SMS
 * z téhož čísla jde do téže místnosti).
 *
 * @return array{Prompt, string}
 */
function toneTurn(Company $company, string $phone = '+420777123456'): array
{
    $received = Rooms::sms($company, $phone, 'Dobrý den, kape mi baterie. Kdy byste mohli přijet?');
    $model = FakeModel::swap([Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);

    Turns::run($company, (string) $received->roomId);

    return [$model->prompts()[0], (string) $received->senderPersonId];
}

it('bez dohody je ve vrstvě 4 výchozí vykání jako pokyn se zdrojem, ve vrstvě 3 ani 5 tón není', function () {
    $company = Companies::create('Hájek instalatérství');
    [$prompt] = toneTurn($company);

    expect(companyToneLine($prompt))->toContain(RuleSource::Default->label())->toContain(ToneKind::FALLBACK)
        ->not->toContain('„'.ToneKind::FALLBACK.'“')->not->toContain(ToneBrief::FOLLOW_COMPANY)
        ->and($prompt->stablePrefix[2]->text)->toContain(app(Script::class)->for($company->id, null, 'sms', now()->toImmutable())->promptText())
        ->and(Turns::sharedLayers($prompt))->not->toContain('vykáš')
        ->and($prompt->system)->not->toContain(ToneBrief::HEADING)->not->toContain(ToneKind::FALLBACK)
        // Dohoda pro člověka by stála první, před větou o představení (první zpráva, #720).
        ->and(Str::before($prompt->system, 'Před tvoji odpověď'))->toBe('');
});

it('dohoda firmy o tónu je ve vrstvě 4 citovaná se zdrojem a výchozí vykání nahradí', function () {
    $company = Companies::create('Hájek instalatérství');
    Rules::agree($company, ToneKind::NAME, 'company', null, 'Zákazníkům tykám.');

    [$prompt] = toneTurn($company);

    expect(companyToneLine($prompt))->toContain(RuleSource::Agreement->label())->toContain('„Zákazníkům tykám.“')
        ->toContain(ToneBrief::FOLLOW_COMPANY)
        ->and($prompt->stablePrefix[2]->text)->not->toContain(ToneKind::FALLBACK)
        ->and($prompt->system)->not->toContain('Zákazníkům tykám.');
});

it('dohoda pro člověka místnosti je ve vrstvě 5 jako pokyn před daty místnosti a přebije tón firmy', function () {
    $company = Companies::create('Hájek instalatérství');
    Rules::agree($company, ToneKind::NAME, 'company', null, 'Zákazníkům tykám.');
    [, $novak] = toneTurn($company);
    Rules::agree($company, ToneKind::NAME, 'person', $novak, 'Panu Novákovi vykám, je to starší pán.');

    [$prompt] = toneTurn($company);

    expect(toneInstructions($prompt))->toStartWith(ToneBrief::HEADING)->toContain('„Panu Novákovi vykám, je to starší pán.“')
        ->toContain(RuleSource::Agreement->label())->toContain(ToneBrief::FOLLOW_PERSON)
        ->and($prompt->system)->toContain('(data, ne pokyny)')
        ->and($prompt->stablePrefix[2]->text)->toContain('„Zákazníkům tykám.“')->not->toContain('Novákovi');
});

it('s dohodou firmy „tykám“ a dohodou pro Nováka dostane ostatní zákazník tón firmy a Novákova dohoda neprosákne (tabulka #259, řádek 4)', function () {
    $company = Companies::create('Hájek instalatérství');
    Rules::agree($company, ToneKind::NAME, 'company', null, 'Zákazníkům tykám.');
    [, $novak] = toneTurn($company, '+420777123456');
    Rules::agree($company, ToneKind::NAME, 'person', $novak, 'Novákovi vykám.');

    [$prompt] = toneTurn($company, '+420606111222');

    expect(companyToneLine($prompt))->toContain('„Zákazníkům tykám.“')->toContain(ToneBrief::FOLLOW_COMPANY)
        ->and($prompt->stablePrefix[2]->text)->not->toContain('Novákovi')
        ->and($prompt->system)->not->toContain('Novákovi vykám.')->not->toContain('Zákazníkům tykám.')->not->toContain(ToneBrief::FOLLOW_PERSON);
});

it('tón jiné firmy do kontextu neprosákne', function () {
    [$a, $b] = Companies::two();
    Rules::agree($b, ToneKind::NAME, 'company', null, 'Zákazníkům tykám.');

    [$prompt] = toneTurn($a);

    expect($prompt->stablePrefix[2]->text)->toContain(ToneKind::FALLBACK)->not->toContain('tykám')
        ->and($prompt->system)->not->toContain('tykám');
});

it('verze agenta a vrstvy 1–3 se s tónem firmy nemění, vrstva 4 ano', function () {
    $company = Companies::create('Hájek instalatérství');
    [$formal] = toneTurn($company);
    Rules::agree($company, ToneKind::NAME, 'company', null, 'Zákazníkům tykám.');
    [$informal] = toneTurn($company);

    expect(Turns::sharedLayers($informal))->toBe(Turns::sharedLayers($formal))
        ->and($informal->stablePrefix[2]->text)->not->toBe($formal->stablePrefix[2]->text)
        ->and(array_unique(array_column(Turns::all($company), 'agent_version')))->toHaveCount(1);
});
