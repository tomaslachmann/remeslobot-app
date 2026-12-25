<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\ForgetMemory\ForgetMemoryTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Memories\Actions\ForgetMemory;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Memories;
use Tests\Support\People;

/*
 * Nástroj `forget_memory` (#905, návrh vybavování v #285): „tohle zapomeň“. Bára ukáže adresou
 * na věc, kterou si pamatuje, a opravdu ji zapomene: příště ji neví. Zapomene jen to, co před
 * řemeslníkem, se kterým mluví, drží; zvyky kolegy ne. Model je fake: že Bára pozná, kterou
 * paměť řemeslník myslí, ověřuje eval a ověření se skutečným modelem.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

afterEach(fn () => Turns::repairInserts());

const FORGET_DOG = 'Zvonit dvakrát, mají psa.';

const FORGET_YARD = 'Sběrný dvůr má v pátek otevřeno do dvanácti.';

/** Paměť řemeslníka scény (bez vazby, není-li řečeno jinak); vrátí její ID. */
function forgetHeld(Appointments $scene, string $text, string $subjectType = 'none', ?string $subjectId = null): string
{
    return Memories::id(Memories::remember($scene->company, $text, $subjectType, $subjectId, actor: $scene->tradesman()));
}

/** Tah, ve kterém model zavolá `forget_memory` s adresou; vrátí výsledek pro model. */
function forgetCall(Appointments $scene, string $address): array
{
    $model = TradesmanTurns::ask($scene, 'Tohle zapomeň.', [Reply::withToolCall(ForgetMemoryTool::NAME, ['address' => $address], id: 'call_forget'), Reply::withText('Dobře.')]);
    $result = ReplyTurns::toolResult($model, 'call_forget');

    return ['text' => $result->content, 'error' => $result->isError];
}

/** Co má Bára v dalším tahu v hlavě: celý stabilní prefix, jak ho dostal model. */
function forgetNextPrefix(Appointments $scene): string
{
    $prompt = TradesmanTurns::ask($scene, 'Co mám zítra?', [Reply::withText('Zítra nic.')])->prompts()[0];

    return implode("\n", array_map(fn (object $segment): string => $segment->text, $prompt->stablePrefix));
}

it('„tohle zapomeň“ zapomene paměť na adrese: text zmizí, Bára ji příště neví a ostatní drží dál', function () {
    $scene = Appointments::scene();
    $dog = forgetHeld($scene, FORGET_DOG);
    $yard = forgetHeld($scene, FORGET_YARD);

    $result = forgetCall($scene, "memories/{$dog}");

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toStartWith(ForgetMemoryTool::FORGOTTEN)
        // Výsledek paměť neopakuje.
        ->and($result['text'])->not->toContain('psa')->not->toContain('klid')
        ->and(Memories::stored($scene->company, $dog))->toMatchArray(['text' => null])
        ->and(Memories::stored($scene->company, $dog)['forgotten_at'])->not->toBeNull()
        ->and(Memories::stored($scene->company, $yard))->toMatchArray(['text' => FORGET_YARD, 'forgotten_at' => null])
        ->and(Memories::writeInput($scene->company, $dog))->not->toHaveKey('text')
        ->and(forgetNextPrefix($scene))->toContain(FORGET_YARD)->not->toContain(FORGET_DOG);
});

it('zapomene i svůj zvyk a paměť o člověku, kterou drží', function (Closure $memory) {
    $scene = Appointments::scene();
    $id = $memory($scene);

    $result = forgetCall($scene, 'memories/'.strtoupper($id));

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toStartWith(ForgetMemoryTool::FORGOTTEN)
        // Výsledek paměť neopakuje.
        ->and($result['text'])->not->toContain('psa')->not->toContain('klid')
        ->and(Memories::stored($scene->company, $id)['text'])->toBeNull();
})->with([
    'zvyk řemeslníka, se kterým mluví' => [fn (Appointments $scene) => forgetHeld($scene, 'Mezi 12 a 13 má klid.', 'tradesman', $scene->workerId)],
    // Paměť o člověku se Báře vybaví až u toho člověka (třeba po search_records); test to vybavení vynechává.
    'paměť o člověku' => [fn (Appointments $scene) => tap(forgetHeld($scene, FORGET_DOG, 'person', People::create($scene->company, 'Karel Malý', '+420602333444')), fn (string $id) => BlindFake::knows($id, 'paměť o člověku z přípravy testu; vybaví se až u toho člověka, test ten krok vynechává'))],
]);

it('co Bára před řemeslníkem nedrží, nezapomene', function (Closure $address) {
    $scene = Appointments::scene();
    $held = forgetHeld($scene, FORGET_DOG);
    [$company, $memoryId, $sent] = $address($scene);
    BlindFake::knows(Str::after($sent, '/'), 'test chyby: adresa, kterou nástroj má odmítnout; test ji posílá schválně');
    $inputsBefore = Memories::inputs($scene->company, ForgetMemory::class);

    $result = forgetCall($scene, $sent);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toStartWith(ForgetMemoryTool::NOTHING_FORGOTTEN)
        ->and(Memories::stored($scene->company, $held))->toMatchArray(['text' => FORGET_DOG, 'forgotten_at' => null])
        ->and($memoryId === null ? null : Memories::stored($company, $memoryId)['text'])->toBe($memoryId === null ? null : 'Kolínko je přechodová lišta.')
        ->and(Memories::inputs($scene->company, ForgetMemory::class))->toBe($inputsBefore);
})->with([
    'zvyk kolegy z téže firmy' => [function (Appointments $scene) {
        $colleague = Companies::user();
        Companies::addMember($scene->company, $colleague);
        $id = forgetHeld($scene, 'Kolínko je přechodová lišta.', 'tradesman', $colleague->id);

        return [$scene->company, $id, "memories/{$id}"];
    }],
    'paměť jiné firmy' => [function () {
        $other = Companies::create('Cizí firma');
        $id = Memories::id(Memories::remember($other, 'Kolínko je přechodová lišta.'));

        return [$other, $id, "memories/{$id}"];
    }],
    'adresa jiného druhu záznamu' => [fn (Appointments $scene) => [$scene->company, null, 'jobs/'.$scene->jobId]],
    'paměť, která není' => [fn (Appointments $scene) => [$scene->company, null, 'memories/'.Str::uuid7()]],
    'není to adresa' => [fn (Appointments $scene) => [$scene->company, null, 'to o psovi']],
    'holé UUID paměti, kterou drží, bez adresy (#1349 kolo 5)' => [function (Appointments $scene) {
        $id = forgetHeld($scene, 'Kolínko je přechodová lišta.');

        return [$scene->company, $id, $id];
    }],
    'už zapomenutá paměť' => [function (Appointments $scene) {
        $id = forgetHeld($scene, 'Kolínko je přechodová lišta.');
        Memories::forget($scene->company, $id);

        return [$scene->company, null, "memories/{$id}"];
    }],
]);

it('paměť, kterou nahradila oprava, už Bára nedrží: zapomíná se přes tu novou, a to i se starším zněním', function () {
    $scene = Appointments::scene();
    $old = forgetHeld($scene, 'Klíče jsou pod rohožkou.');
    $new = Memories::id(Memories::remember($scene->company, 'Klíče jsou u sousedky.', supersedes: $old, actor: $scene->tradesman()));
    BlindFake::knows($old, 'test chyby: nahrazené znění Bára nedrží, test posílá jeho adresu schválně');

    $viaOld = forgetCall($scene, "memories/{$old}");

    expect($viaOld['error'])->toBeTrue()
        ->and($viaOld['text'])->toStartWith(ForgetMemoryTool::NOTHING_FORGOTTEN)
        ->and(Memories::stored($scene->company, $old)['text'])->toBe('Klíče jsou pod rohožkou.');

    $viaNew = forgetCall($scene, "memories/{$new}");

    expect($viaNew['text'])->toStartWith(ForgetMemoryTool::FORGOTTEN)
        ->and(Memories::stored($scene->company, $new)['text'])->toBeNull()
        ->and(Memories::stored($scene->company, $old)['text'])->toBeNull();
});

it('riziko nese zapomenutí paměti: za řemeslníka bez potvrzení, zákazník nikdy, jen v rozhovoru s řemeslníkem', function () {
    $tool = app(TurnTools::class)->get(ForgetMemoryTool::NAME);

    expect($tool->riskType())->toBe(ForgetMemory::class)
        ->and(ToolClasses::of($tool))->toBe('forbidden_for_customer')
        ->and($tool->modes())->toBe([AssistantMode::Tradesman]);
});

it('obnovený tah po zapomenutí vrátí původní výsledek, i když paměť už na adrese nenajde', function () {
    $scene = Appointments::scene();
    $dog = forgetHeld($scene, FORGET_DOG);
    $model = FakeModel::swap([Reply::withToolCall(ForgetMemoryTool::NAME, ['address' => "memories/{$dog}"], id: 'call_forget'), Reply::withText('Dobře.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Tohle zapomeň.']);

    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class)
        ->and(Memories::stored($scene->company, $dog)['text'])->toBeNull();
    Turns::repairInserts();
    TradesmanTurns::run($scene);

    $result = ReplyTurns::toolResult($model, 'call_forget');
    expect($result->isError)->toBeFalse()
        ->and($result->content)->toStartWith(ForgetMemoryTool::FORGOTTEN)
        ->and(Memories::inputs($scene->company, ForgetMemory::class))->toHaveCount(1);
});
