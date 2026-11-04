<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\TradesmanTestMode;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Rooms;

/*
 * Persona parťáka v kontextu tahu (#398, návrh §1.2 vrstva 4): jméno, rod a oslovení řemeslníka
 * jsou data persony firmy, ne věta natvrdo. Vrstvy 1–3 jsou pro všechny firmy stejné a na
 * personu se jen odvolávají; vrstva 3 nese počet volání nástrojů ze stropu režimu. Popis
 * `ask_tradesman` nese pravidla otázky (#398, #399: „může otázky logicky slučovat, ale nesmí se
 * ztratit“).
 */

uses(CistaDatabaze::class);

beforeEach(fn () => Turns::registerTestModules());

/** Prompt prvního volání modelu v tahu nad SMS (nová firma, když žádnou nedostane). */
function personaTurnPrompt(?Company $company = null): Prompt
{
    $company ??= Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($company, '+420777123456', 'Můžete mi při výměně kotle odvézt i ten starý?')->roomId;
    $model = FakeModel::swap([Reply::withText('Zeptám se.')]);

    Turns::run($company, $room);

    return $model->prompts()[0];
}

/** Prompt tahu testovacího režimu řemeslníka (zdroj `phone`) s jiným stropem volání. */
function tradesmanTurnPrompt(): Prompt
{
    $company = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::hiddenCall($company, 'call-1', 'Vzkaz: ozvěte se.')->roomId;
    $model = FakeModel::swap([Reply::withText('Rozumím.')]);

    Turns::run($company, $room, AssistantMode::Tradesman);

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

/** Vrstvy 1–3: ústava, instrukce režimu a definice nástrojů. */
function sharedLayers(Prompt $prompt): string
{
    return json_encode([$prompt->stablePrefix[0]->text, $prompt->stablePrefix[1]->text, array_map(fn (Tool $tool) => [$tool->name, $tool->description, $tool->parametersSchema], $prompt->tools)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

it('vrstva 4 nese výchozí personu firmy: Bára, ženský rod a tykání řemeslníkovi', function () {
    $company = personaTurnPrompt()->stablePrefix[2]->text;

    expect($company)->toStartWith('Firma: Hájek instalatérství')
        ->toContain('Parťák: jmenuješ se Bára, jsi AI asistentka řemeslníka. O sobě mluvíš v ženském rodě')
        ->toContain('Řemeslníkovi tykáš')
        ->not->toContain('Řemeslníkovi vykáš');
});

it('jméno, rod a oslovení řemeslníka berou se z persony, ne z textu promptu', function () {
    usePersona(new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Formal));

    $company = personaTurnPrompt()->stablePrefix[2]->text;

    expect($company)->toContain('Parťák: jmenuješ se Karel, jsi AI asistent řemeslníka. O sobě mluvíš v mužském rodě')
        ->toContain('Řemeslníkovi vykáš')
        ->not->toContain('Bára')
        ->not->toContain('Řemeslníkovi tykáš');
});

it('jméno parťáka je z firmy tahu (companies.assistant_name), jméno jiné firmy do kontextu neprosákne', function () {
    [$a, $b] = Firmy::dve();
    DB::connection(Connections::OWNER)->table('companies')->where('id', $a->id)->update(['assistant_name' => 'Pepa']);
    DB::connection(Connections::OWNER)->table('companies')->where('id', $b->id)->update(['assistant_name' => 'Zdena']);

    $first = personaTurnPrompt($a)->stablePrefix[2]->text;
    $second = personaTurnPrompt($b)->stablePrefix[2]->text;

    expect($first)->toContain('Parťák: jmenuješ se Pepa,')->not->toContain('Zdena')->not->toContain('Bára')
        ->and($second)->toContain('Parťák: jmenuješ se Zdena,')->not->toContain('Pepa');
});

it('verze agenta a vrstvy 1–3 se se změnou persony nemění, vrstva 4 ano', function () {
    $company = Firmy::vytvor('Hájek instalatérství');
    $female = personaTurnPrompt($company);
    usePersona(new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Formal));
    $male = personaTurnPrompt($company);

    expect(sharedLayers($male))->toBe(sharedLayers($female))
        ->and(sharedLayers($female))->not->toContain('Bára')->not->toContain('tykáš')
        ->and($female->stablePrefix[0]->text)->toContain('v části „Parťák“')
        ->and($male->stablePrefix[2]->text)->not->toBe($female->stablePrefix[2]->text)
        ->and(array_unique(array_column(Turns::all($company), 'agent_version')))->toHaveCount(1);
});

it('vrstva 3 nese počet volání nástrojů v tahu ze stropu režimu, ne číslo v textu', function () {
    $limit = app(TurnModes::class)->of(AssistantMode::Customer)->toolCallLimit();
    TradesmanTestMode::$limit = 3;

    expect(personaTurnPrompt()->stablePrefix[1]->text)->toContain("Na tento tah máš nejvýš {$limit} volání nástrojů.")
        ->and(tradesmanTurnPrompt()->stablePrefix[1]->text)->toBe("Testovací režim řemeslníka.\nNa tento tah máš nejvýš 3 volání nástrojů. Po posledním tah skončí a co se do nich nevejde, se ztratí.");
});

it('výsledek posledního nástroje odpovědi nese, kolik volání v tahu zbývá, podle stropu režimu a kroků tahu', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $room = (string) Rooms::sms($a, '+420777123456', 'odvezete kotel? a můžu platit kartou?')->roomId;
    $limit = app(TurnModes::class)->of(AssistantMode::Customer)->toolCallLimit();
    $model = FakeModel::swap([
        Reply::withToolCall('lookup', [], id: 'call_1'),
        Reply::withToolCall('lookup', [], id: 'call_2'),
        Reply::withText('Předám to.'),
    ]);

    Turns::run($a, $room);
    [, $second, $third] = $model->prompts();

    expect($second->messages[2])->toEqual(Turns::toolResults($limit - 1, new ToolResult('call_1', 'Stav: vše v pořádku.')))
        ->and($third->messages[4])->toEqual(Turns::toolResults($limit - 2, new ToolResult('call_2', 'Stav: vše v pořádku.')));
});

it('popis ask_tradesman: žádný dotaz se neztratí, různá rozhodnutí zvlášť, sloučit jen tutéž věc nebo zbytek nad volání', function () {
    $definition = app(TurnTools::class)->get(AskTradesmanTool::NAME)->definition();
    $schema = json_decode($definition->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect($definition->description)->toContain('Žádný dotaz zákazníka, na který potřebuješ řemeslníka, se nesmí ztratit')
        ->toContain('Různá rozhodnutí polož jako samostatné otázky, jednu po druhé, i když přišla v jedné zprávě')
        ->toContain('Do jedné otázky smíš sloučit jen dotazy na tutéž věc')
        ->toContain('nebo zbylé dotazy, když by se samostatné otázky nevešly do volání nástrojů, která v tahu máš')
        ->toContain('Kombinace odpovědí na různé dotazy nejsou možnosti: takovou otázku polož bez možností.')
        ->not->toContain('nespojuj')
        ->and($schema['properties']['question']['description'])->toContain('oslovuješ ho a o sobě mluvíš, jak stojí v části „Parťák“, ne podle zprávy zákazníka')
        ->toContain('Co zákazník chce, řekni přesně, nic nezamlč ani neposuň')
        ->toContain('v uvozovkách smíš uvést jen jeho konkrétní slova');
});

it('popis možností ask_tradesman: odpovědi řemeslníka v 1. osobě na celou otázku, bez kombinací a úkonů mimo nástroje', function () {
    $schema = json_decode(app(TurnTools::class)->get(AskTradesmanTool::NAME)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect($schema['properties']['options']['description'])->toContain('Každá je jeho odpověď v 1. osobě')
        ->toContain('a odpovídá na celou otázku.')
        ->toContain('Možnosti nikdy neskládej z odpovědí na různé dotazy')
        ->toContain('otázka na víc rozhodnutí je bez možností')
        ->toContain('nežádá po tobě úkon, který nemáš mezi nástroji')
        ->and($schema['properties']['options']['maxItems'])->toBe(AskTradesmanTool::MAX_OPTIONS);
});

it('instrukce režimu zákazník: žádný dotaz se neztratí, bez pevného počtu otázek a bez rozporu s možnostmi', function () {
    $instructions = personaTurnPrompt()->stablePrefix[1]->text;

    expect($instructions)->toContain('žádný dotaz zákazníka se nesmí ztratit')
        ->toContain('Různá rozhodnutí polož jako samostatné otázky, jednu po druhé, i když přišla v jedné zprávě')
        ->toContain('Sloučit smíš jen dotazy na tutéž věc, nebo zbylé dotazy')
        ->toContain('Otázka na víc rozhodnutí je bez možností.')
        ->toContain('Zákazníkovi vykáš.')
        ->not->toContain('s vlastními možnostmi')
        ->not->toContain('nejvýš jeden nástroj');
});
