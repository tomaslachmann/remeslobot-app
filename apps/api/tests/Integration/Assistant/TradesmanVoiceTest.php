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
use App\Domain\Events\CueSubject;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Rules;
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

it('při zamyšlení má Bára týž speaks_for ve složce, ať o řemeslníkovi zákazníkovi píše jménem; bez tvarů jména tam není', function () {
    $room = Dossiers::room($this->scene->company, $this->scene->customerId);
    $unnamed = Dossiers::of($this->scene->company, CueSubject::ROOM, $room);
    voiceNamed($this->scene);

    expect($unnamed)->toHaveKey('who')->not->toHaveKey('speaks_for')
        ->and(Dossiers::of($this->scene->company, CueSubject::ROOM, $room)['speaks_for'])->toBe(TradesmanTurns::subject(voicePrompt($this->scene)->system)['conversation']['speaks_for']);
});

it('bez tvarů jména speaks_for v rozhovoru chybí, jméno se nevymýšlí', function () {
    expect(TradesmanTurns::subject(voicePrompt($this->scene)->system)['conversation'])->toHaveKey('history')->not->toHaveKey('speaks_for');
});

it('u pole text každého nástroje, který zákazníkovi píše, stojí jednou totéž: ve zprávě mluví Bára a o řemeslníkovi se píše jménem ve 3. osobě', function (string $name) {
    $tool = array_values(array_filter(voicePrompt($this->scene)->tools, fn ($tool) => $tool->name === $name))[0];
    $text = json_decode($tool->parametersSchema, true, flags: JSON_THROW_ON_ERROR)['properties']['text']['description'];

    // Pravidlo hlasu tam, kde model zprávu píše (live37), a jen tam: popis nástroje ani pokyny režimu ho neopakují.
    expect($text)->toContain(CustomerVoice::ABOUT_HIM)
        ->and($tool->description)->not->toContain(CustomerVoice::ABOUT_HIM)->not->toContain('odejde pod jeho jménem')
        ->and(voiceInstructions())->not->toContain('speaks_for')->not->toContain('ve 3. osobě');
})->with([OfferAppointmentTool::NAME, RescheduleAppointmentTool::NAME, CancelAppointmentTool::NAME, WriteCustomerTool::NAME]);

it('odmítnutí kvůli představení nese i to, kdo ve zprávě mluví, ať stačí jeden další pokus', function () {
    Outbound::registerTestModules();
    Rules::messagesDefault($this->scene->company);
    BlindFake::knows($this->scene->customerId, 'zákazník scény z přípravy testu');
    $model = TradesmanTurns::ask($this->scene, 'Napiš jí, že přijdu ve středu v 8.', [
        fn () => Reply::withToolCall(WriteCustomerTool::NAME, ['person_id' => $this->scene->customerId, 'text' => 'Dobrý den, přijdu ve středu v 8:00.', 'topic' => 'appointments'], id: 'call_write'),
        Reply::withText('Dobře.'),
    ]);
    [[$result, $error]] = ReplyTurns::results($model);

    expect($error)->toBeTrue()->and($result)->toContain('začne představení')->toContain(CustomerVoice::ABOUT_HIM);
});

it('pokyny režimu nemají pokyn psát zákazníkovi v 1. osobě řemeslníka, ani u zprávy, kterou chce nejdřív vidět', function () {
    $instructions = voiceInstructions();

    expect($instructions)->not->toContain('jako by ji psal on sám')
        ->not->toContain('Ta zpráva odejde pod jeho jménem')
        ->toContain('Nic, co neřekl, ke zprávě nepřidávej.');
});

it('nástroje termínů říkají, že představení přidá kód', function () {
    $tools = array_column(array_map(fn ($tool) => [$tool->name, $tool->description], voicePrompt($this->scene)->tools), 1, 0);

    foreach ([OfferAppointmentTool::NAME, RescheduleAppointmentTool::NAME, CancelAppointmentTool::NAME] as $name) {
        expect($tools[$name])->toContain(CustomerVoice::NO_OPENING);
    }
});
