<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Tool;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Rooms;

/*
 * Persona parťáka v kontextu tahu (#398, návrh §1.2 vrstva 4): jméno, rod a oslovení řemeslníka
 * jsou data persony firmy, ne věta natvrdo. Vrstvy 1–3 jsou pro všechny firmy stejné a na
 * personu se jen odvolávají. Popis `ask_tradesman` nese pravidla otázky (#398, #399, #345 Q1).
 */

uses(CistaDatabaze::class);

beforeEach(fn () => Turns::registerTestModules());

/** Prompt prvního volání modelu v tahu zákazníka nad SMS. */
function customerTurnPrompt(): Prompt
{
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'Můžete mi při výměně kotle odvézt i ten starý?')->roomId;
    $model = FakeModel::swap([Reply::withText('Zeptám se.')]);

    Turns::run($a, $room);

    return $model->prompts()[0];
}

function usePersona(AssistantPersona $persona): void
{
    app()->instance(AssistantPersonas::class, new readonly class($persona) implements AssistantPersonas
    {
        public function __construct(private AssistantPersona $persona) {}

        public function of(string $companyId): AssistantPersona
        {
            return $this->persona;
        }
    });
}

it('vrstva 4 nese výchozí personu firmy: Bára, ženský rod a tykání řemeslníkovi', function () {
    $company = customerTurnPrompt()->stablePrefix[2]->text;

    expect($company)->toStartWith('Firma: Hájek instalatérství')
        ->toContain('Parťák: jmenuješ se Bára, jsi AI asistentka řemeslníka. O sobě mluvíš v ženském rodě')
        ->toContain('Řemeslníkovi tykáš')
        ->not->toContain('Řemeslníkovi vykáš');
});

it('jméno, rod a oslovení řemeslníka berou se z persony, ne z textu promptu', function () {
    usePersona(new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Formal));

    $company = customerTurnPrompt()->stablePrefix[2]->text;

    expect($company)->toContain('Parťák: jmenuješ se Karel, jsi AI asistent řemeslníka. O sobě mluvíš v mužském rodě')
        ->toContain('Řemeslníkovi vykáš')
        ->not->toContain('Bára')
        ->not->toContain('Řemeslníkovi tykáš');
});

it('vrstvy 1–3 personu neobsahují, jen se na ni odvolávají; verze agenta na personě nezávisí', function () {
    $prompt = customerTurnPrompt();
    $shared = json_encode([$prompt->stablePrefix[0]->text, $prompt->stablePrefix[1]->text, array_map(fn (Tool $tool) => [$tool->description, $tool->parametersSchema], $prompt->tools)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $version = app(TurnContext::class)->agentVersion(AssistantMode::Customer);
    usePersona(new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Formal));

    expect($shared)->not->toContain('Bára')->not->toContain('tykáš')
        ->and($prompt->stablePrefix[0]->text)->toContain('v části „Parťák“')
        ->and($prompt->stablePrefix[1]->text)->toContain('Zákazníkovi vykáš.')
        ->and(app(TurnContext::class)->agentVersion(AssistantMode::Customer))->toBe($version);
});

it('popis ask_tradesman: jedna otázka = jedno rozhodnutí, víc rozhodnutí = víc volání bez kombinací možností', function () {
    $definition = app(TurnTools::class)->get(AskTradesmanTool::NAME)->definition();
    $schema = json_decode($definition->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect($definition->description)->toContain('Jedna otázka = jedno rozhodnutí.')
        ->toContain('zavolej nástroj pro každé zvlášť')
        ->toContain('nikdy je nespojuj do jedné otázky ani do kombinací možností')
        ->and($schema['properties']['question']['description'])->toContain('na jedno rozhodnutí')
        ->toContain('přepiš ho do oslovení řemeslníka a do svého rodu, jak stojí v části „Parťák“');
});

it('popis možností ask_tradesman: odpovědi řemeslníka v 1. osobě na celou otázku, žádný úkon mimo nástroje', function () {
    $schema = json_decode(app(TurnTools::class)->get(AskTradesmanTool::NAME)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect($schema['properties']['options']['description'])->toContain('Každá je jeho odpověď v 1. osobě')
        ->toContain('odpovídá na celou otázku; když to nejde, možnosti vynech')
        ->toContain('nežádá po tobě úkon, který nemáš mezi nástroji')
        ->and($schema['properties']['options']['maxItems'])->toBe(AskTradesmanTool::MAX_OPTIONS);
});

it('instrukce režimu zákazník: různá rozhodnutí jako samostatné otázky, bez pevného počtu otázek', function () {
    $instructions = customerTurnPrompt()->stablePrefix[1]->text;

    expect($instructions)->toContain('každé jeho rozhodnutí je samostatná otázka s vlastními možnostmi')
        ->toContain('položíš dvě otázky za sebou, ne jednu společnou')
        ->not->toContain('nejvýš jeden nástroj');
});
