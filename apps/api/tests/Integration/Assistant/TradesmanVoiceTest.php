<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Principal\Principal;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Za koho Bára zákazníkovi píše z rozhovoru s řemeslníkem (#2064 díl 3, zakladatel 17. 12. 2026: „Vždy Bářina
 * (Doporučeno)“): tah řemeslníka zná, jak o něm se zákazníkem mluví (`speaks_for`, týž zastupovaný jako v jejím
 * představení), a pokyn k 1. osobě platí jen pro kartu se zněním pod jeho jménem. Model je fake: že Bára napíše
 * „pan Hájek přijde“, ověřuje živá zkouška.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
});

afterEach(fn () => Turns::repairInserts());

/** Zastupovaný člen firmy scény dostane rod a tvary jména (jako po `propose_account_name_forms`). */
function voiceNamed(Appointments $scene): void
{
    $owner = CompanyContext::run($scene->company->id, fn (): ?string => Principal::memberId($scene->company->id));
    DB::connection(Connections::OWNER)->table('users')->where('id', $owner)->update([
        'gender' => 'male',
        'short_name' => 'Hájek',
        'name_forms' => json_encode(['genitive' => 'Hájka', 'dative' => 'Hájkovi', 'accusative' => 'Hájka', 'instrumental' => 'Hájkem']),
    ]);
}

function voicePrompt(Appointments $scene): Prompt
{
    return TradesmanTurns::ask($scene, 'Napiš paní Novákové, že přijdu zítra v osm.', [Reply::withText('Dobře.')])->prompts()[0];
}

it('rozhovor nese speaks_for: jak o něm Bára mluví se zákazníkem, týž člověk jako v jejím představení', function () {
    voiceNamed($this->scene);

    $speaksFor = TradesmanTurns::subject(voicePrompt($this->scene)->system)['speaks_for'];
    $opening = CompanyContext::run($this->scene->company->id, fn (): string => app(FirstContact::class)->opening($this->scene->company->id, null));

    expect($speaksFor)->toBe(['name' => 'pan Hájek', 'genitive' => 'pana Hájka', 'dative' => 'panu Hájkovi', 'accusative' => 'pana Hájka', 'instrumental' => 'panem Hájkem'])
        ->and($opening)->toContain("asistentka {$speaksFor['genitive']}");
});

it('bez tvarů jména speaks_for v rozhovoru chybí, jméno se nevymýšlí', function () {
    expect(TradesmanTurns::subject(voicePrompt($this->scene)->system))->not->toHaveKey('speaks_for');
});

it('write_customer i pokyny režimu říkají, že Bára píše za sebe a o něm jménem ze speaks_for', function () {
    $prompt = voicePrompt($this->scene);
    $write = array_values(array_filter($prompt->tools, fn ($tool) => $tool->name === WriteCustomerTool::NAME))[0];
    $instructions = implode("\n", array_map(fn ($segment) => $segment->text, $prompt->stablePrefix));

    expect($write->description)->toContain('ne za něj v 1. osobě')->toContain('jménem ze speaks_for')
        ->and($instructions)->toContain('ne za něj v 1. osobě: o něm zákazníkovi mluvíš jménem ze speaks_for');
});

it('pokyn k 1. osobě platí jen pro kartu se zněním pod jeho jménem, ne pro každou zprávu zákazníkovi', function () {
    $instructions = implode("\n", array_map(fn ($segment) => $segment->text, voicePrompt($this->scene)->stablePrefix));

    expect($instructions)->toContain('Jen zpráva z draft_customer_message odejde pod jeho jménem jako jeho vlastní, tak jen tu piš jeho slovy v 1. osobě')
        ->not->toContain('Ta zpráva odejde pod jeho jménem');
});
