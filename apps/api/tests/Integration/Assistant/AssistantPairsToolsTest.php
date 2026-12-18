<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AssistantPairs\ChooseAssistantPairTool;
use App\Domain\Assistant\Tools\AssistantPairs\OfferAssistantPairsTool;
use App\Domain\Company\Actions\ChooseAssistantPair;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\Pairs\AssistantPair;
use App\Domain\Conversation\Blocks\BlockTypes;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;

/*
 * Čtyři dvojice jméno a hlas (#1649). Tabulka chování:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Chci jiný hlas“, Bára zavolá nabídku | blok `assistant_pairs` se čtyřmi dvojicemi, nic se nezapíše |
 * | ťuknutí na Tomáše, Bára zavolá volbu | jméno Tomáš, rod muž a klíč dvojice zapsané, persona je čte od další zprávy |
 * | tatáž dvojice znovu | beze změny verze a bez druhé události |
 * | po přejmenování větou ťuknutí na tutéž dvojici | zapíše se znovu (jméno se vrátí) |
 * | neznámý klíč | odmítnuto, nic se nezapíše |
 * | firma, která nevybrala | zůstává Bára, žena |
 * | zákazník | operace není |
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

afterEach(fn () => Turns::repairInserts());

/** Řádek firmy: jméno, rod, klíč hlasu a verze. */
function pairRow(Company $company): array
{
    return CompanyContext::run($company->id, function () use ($company): array {
        $row = Company::query()->findOrFail($company->id);

        return [$row->assistant_name, $row->assistant_gender, $row->assistant_voice, $row->version];
    });
}

it('nabídne čtyři dvojice jako blok a nic nezapíše', function () {
    $scene = Appointments::scene();
    $before = pairRow($scene->company);

    TradesmanTurns::ask($scene, 'Chci jiný hlas.', [Reply::withToolCall(OfferAssistantPairsTool::NAME, [], id: 'call_offer'), Reply::withText('Vyber si.')]);
    $block = TradesmanTurns::lastBlock($scene);

    expect($block['type'])->toBe('assistant_pairs')
        ->and(array_column($block['slots']['pairs'], 'name'))->toBe(['Bára', 'Eva', 'Tomáš', 'Petr'])
        ->and(array_column($block['slots']['pairs'], 'gender'))->toBe(['female', 'female', 'male', 'male'])
        ->and($block['slots']['pairs'][2])->toEqual(['key' => 'tomas', 'name' => 'Tomáš', 'gender' => 'male', 'voice' => 'mužský hlas', 'description' => 'klidný, hluboký', 'sample_url' => null])
        ->and(pairRow($scene->company))->toBe($before);
    app(BlockTypes::class)->validate('assistant_pairs', $block['slots']);
});

it('ťuknutí na Tomáše zapíše jméno, rod i klíč a persona je čte od další zprávy', function () {
    $scene = Appointments::scene();
    expect(app(AssistantPersonas::class)->of($scene->company->id)->name)->toBe('Bára');

    TradesmanTurns::ask($scene, 'Tomáš.', [Reply::withToolCall(ChooseAssistantPairTool::NAME, ['pair' => 'tomas'], id: 'call_choose'), Reply::withText('Teď jsem Tomáš.')]);
    $persona = app(AssistantPersonas::class)->of($scene->company->id);

    expect(pairRow($scene->company))->toEqual(['Tomáš', 'male', 'tomas', 2])
        ->and([$persona->name, $persona->gender])->toBe(['Tomáš', AssistantGender::Male]);
});

it('tatáž dvojice znovu verzi nemění a událost je jen jedna, neznámý klíč se nezapíše', function () {
    $scene = Appointments::scene();
    $actions = app(Actions::class);
    $tradesman = Actor::tradesman($scene->company->id, $scene->workerId);

    $actions->run($tradesman, new ChooseAssistantPair('eva'));
    $again = $actions->run($tradesman, new ChooseAssistantPair('eva'));
    $unknown = $actions->run($tradesman, new ChooseAssistantPair('jitka'));

    expect($again->data)->toEqual(['version' => 2, 'pair' => 'eva', 'name' => 'Eva'])
        ->and($unknown->ok())->toBeFalse()
        ->and(pairRow($scene->company)[0])->toBe('Eva')
        ->and(array_column(CompanyActions::events($scene->company, 'company.assistant_pair_chosen'), 'payload'))->toBe([['version' => 2]]);
});

it('po přejmenování větou se ťuknutí na původní dvojici zapíše znovu a rod se vrátí podle dvojice', function () {
    $scene = Appointments::scene();
    $actions = app(Actions::class);
    $tradesman = Actor::tradesman($scene->company->id, $scene->workerId);
    $actions->run($tradesman, new ChooseAssistantPair('bara'));
    DB::connection(Connections::OWNER)->table('companies')->where('id', $scene->company->id)->update(['assistant_name' => 'Jitka']);

    $back = $actions->run($tradesman, new ChooseAssistantPair('bara'));

    expect($back->ok())->toBeTrue()
        ->and(pairRow($scene->company)[0])->toBe('Bára')
        ->and(array_column(CompanyActions::events($scene->company, 'company.assistant_pair_chosen'), 'payload'))->toHaveCount(2);
});

it('Bára, Tomáš, Eva: rod se po poslední volbě vrátí na ženu a mužská dvojice se představí jako asistent', function () {
    $scene = Appointments::scene();
    $actions = app(Actions::class);
    $tradesman = Actor::tradesman($scene->company->id, $scene->workerId);

    $actions->run($tradesman, new ChooseAssistantPair('tomas'));
    $male = app(AssistantPersonas::class)->of($scene->company->id);
    $actions->run($tradesman, new ChooseAssistantPair('eva'));

    expect(AiDisclosure::text($male))->toContain('Tomáš, AI asistent ')
        ->and(AiDisclosure::text(app(AssistantPersonas::class)->of($scene->company->id)))->toContain('Eva, AI asistentka ')
        ->and(pairRow($scene->company))->toEqual(['Eva', 'female', 'eva', 3]);
});

it('zákazník dvojici nevybere a čtyři dvojice jsou jen čtyři známé klíče', function () {
    $scene = Appointments::scene();

    $result = app(Actions::class)->run($scene->customer(), new ChooseAssistantPair('petr'));

    expect($result->ok())->toBeFalse()
        ->and(pairRow($scene->company)[0])->toBe('Bára')
        ->and(array_column(AssistantPair::cases(), 'value'))->toBe(['bara', 'eva', 'tomas', 'petr']);
});
