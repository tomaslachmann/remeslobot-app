<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\TradesmanMode;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CustomerVoice\CustomerVoice;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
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
use Tests\Support\Users\NamedMembers;

/*
 * Za koho Bára zákazníkovi píše z rozhovoru s řemeslníkem (#2064 díl 3, zakladatel 17. 12. 2026: „Vždy Bářina
 * (Doporučeno)“): tah řemeslníka zná, jak o něm se zákazníkem mluví (`speaks_for`, týž zastupovaný jako v jejím
 * představení), a pokyn psát v 1. osobě řemeslníka z pokynů režimu zmizel. Model je fake: že Bára napíše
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

/**
 * Zastupovaný člen firmy scény dostane rod a tvary jména (jako po `propose_account_name_forms`).
 *
 * @param  array<string, string>  $forms  tvary jako {@see NamedMembers::HAJEK}
 */
function voiceNamed(Appointments $scene, string $gender = 'male', array $forms = NamedMembers::HAJEK): void
{
    $owner = CompanyContext::run($scene->company->id, fn (): ?string => Principal::memberId($scene->company->id));
    DB::connection(Connections::OWNER)->table('users')->where('id', $owner)->update([
        'gender' => $gender,
        'short_name' => $forms['short_name'],
        'initial' => $forms['initial'],
        'name_forms' => json_encode(array_intersect_key($forms, array_flip(['genitive', 'dative', 'accusative', 'instrumental']))),
    ]);
}

/** Pokyny režimu řemeslníka, jak jdou modelu (vrstva 3). */
function voiceInstructions(): string
{
    return app(TradesmanMode::class)->instructions();
}

function voicePrompt(Appointments $scene): Prompt
{
    return TradesmanTurns::ask($scene, 'Napiš paní Novákové, že přijdu zítra v osm.', [Reply::withText('Dobře.')])->prompts()[0];
}

it('rozhovor nese speaks_for: jak o něm Bára mluví se zákazníkem, týž člověk jako v jejím představení', function () {
    voiceNamed($this->scene);

    $speaksFor = TradesmanTurns::subject(voicePrompt($this->scene)->system)['conversation']['speaks_for'];
    $opening = CompanyContext::run($this->scene->company->id, fn (): string => app(FirstContact::class)->opening($this->scene->company->id, null));

    expect($speaksFor)->toBe(['name' => 'pan Hájek', 'genitive' => 'pana Hájka', 'dative' => 'panu Hájkovi', 'accusative' => 'pana Hájka', 'instrumental' => 'panem Hájkem'])
        ->and($opening)->toContain("asistentka {$speaksFor['genitive']}");
});

it('zastupovaná žena: speaks_for je „paní“ ve všech pádech a s tvary jejího jména, jako v představení', function () {
    voiceNamed($this->scene, 'female', NamedMembers::HAJKOVA);

    $speaksFor = TradesmanTurns::subject(voicePrompt($this->scene)->system)['conversation']['speaks_for'];
    $opening = CompanyContext::run($this->scene->company->id, fn (): string => app(FirstContact::class)->opening($this->scene->company->id, null));

    expect($speaksFor)->toBe(['name' => 'paní Hájková', 'genitive' => 'paní Hájkové', 'dative' => 'paní Hájkové', 'accusative' => 'paní Hájkovou', 'instrumental' => 'paní Hájkovou'])
        ->and($opening)->toContain('asistentka paní Hájkové');
});

it('bez tvarů jména speaks_for v rozhovoru chybí, jméno se nevymýšlí', function () {
    expect(TradesmanTurns::subject(voicePrompt($this->scene)->system)['conversation'])->toHaveKey('history')->not->toHaveKey('speaks_for');
});

it('write_customer říká, že Bára píše za sebe a o něm jménem ze speaks_for, a pokyny režimu to neopakují', function () {
    $prompt = voicePrompt($this->scene);
    $write = array_values(array_filter($prompt->tools, fn ($tool) => $tool->name === WriteCustomerTool::NAME))[0];

    // Pravidlo hlasu jednou (review #2164 L1): i s náhradou pro firmu bez tvarů jména jen v CustomerVoice.
    expect($write->description)->toContain(CustomerVoice::ABOUT_HIM)
        ->and(CustomerVoice::ABOUT_HIM)->toContain('jménem ze speaks_for')->toContain('bez speaks_for o něm mluv jako o řemeslníkovi')
        ->and(voiceInstructions())->not->toContain('ne za něj v 1. osobě')->not->toContain('bez speaks_for');
});

it('pokyny režimu nemají pokyn psát zákazníkovi v 1. osobě řemeslníka, ani u zprávy, kterou chce nejdřív vidět', function () {
    $instructions = voiceInstructions();

    expect($instructions)->not->toContain('jako by ji psal on sám')
        ->not->toContain('Ta zpráva odejde pod jeho jménem')
        ->toContain('Nic, co neřekl, ke zprávě nepřidávej.');
});

it('nástroje termínů mají týž Bářin hlas jako write_customer, ne zprávu pod jeho jménem v 1. osobě', function () {
    $tools = array_column(array_map(fn ($tool) => [$tool->name, $tool->description], voicePrompt($this->scene)->tools), 1, 0);

    foreach ([OfferAppointmentTool::NAME, RescheduleAppointmentTool::NAME, CancelAppointmentTool::NAME, WriteCustomerTool::NAME] as $name) {
        expect($tools[$name])->toContain(CustomerVoice::ABOUT_HIM)->not->toContain('odejde pod jeho jménem');
    }
    foreach ([OfferAppointmentTool::NAME, RescheduleAppointmentTool::NAME, CancelAppointmentTool::NAME] as $name) {
        expect($tools[$name])->toContain(CustomerVoice::NO_OPENING);
    }
});
