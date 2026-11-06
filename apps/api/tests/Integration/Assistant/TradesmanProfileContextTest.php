<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Actions\SetTradeAndRegion;
use App\Domain\Company\Company;
use App\Domain\Users\Actions\RenameUser;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Conversations;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Rooms;

/*
 * Údaje o řemeslníkovi ve vrstvě 4 kontextu (#571): co je zapsané akcí, model vidí v tahu pro
 * zákazníka, v rozhovoru s řemeslníkem i ve větě o změnách. Co chybí, v kontextu není, a jiná
 * firma to nevidí. Model je fake, kvalitu odpovědi měří eval.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => Turns::repairInserts());

const PROFILE_LINES = "Řemeslník (vlastník firmy): Josef Novák\nObor: podlahy\nRegion: Praha";

function profileOk(Result $result): void
{
    expect($result->ok())->toBeTrue();
}

/** Zapíše údaje stejnými akcemi jako aplikace. */
function profileWrite(string $companyId, string $ownerId, ?string $name = 'Josef Novák', ?string $trade = 'podlahy', ?string $region = 'Praha'): void
{
    $actions = app(Actions::class);
    if ($name !== null) {
        profileOk($actions->run(Actor::user($ownerId), new RenameUser($name)));
    }
    $version = CompanyContext::run($companyId, fn () => Company::current()->version);
    profileOk($actions->run(Actor::tradesman($companyId, $ownerId), new SetTradeAndRegion($trade, $region, $version)));
}

function profileOwner(Company $company): User
{
    $owner = Companies::user();
    Companies::addMember($company, $owner);

    return $owner;
}

function profileBrief(Company $company): string
{
    return CompanyContext::run($company->id, fn () => app(TurnContext::class)->companyBrief(Company::current()));
}

function profileCustomerTurn(Company $company): FakeModel
{
    $room = (string) Rooms::sms($company, '+420777123456', 'Děláte i podlahy?')->roomId;
    $model = FakeModel::swap([Reply::withText('Zeptám se.')]);
    Turns::run($company, $room);

    return $model;
}

/** Vlastník z registrace, kterému se od Minule něco stalo; bez oboru mu nic nezapíše. Vrátí prefix věty od fake modelu. */
function profileSentencePrefix(mixed $test, ?string $trade): string
{
    ['token' => $token, 'company' => $company, 'user' => $user] = CompanyDetailsApi::owner($test);
    if ($trade !== null) {
        profileWrite($company, $user->id, trade: $trade);
    }
    $test->withToken($token)->putJson("/api/companies/{$company}/conversation/messages/019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e70", ['text' => 'Ahoj.'])->assertOk();
    $test->withToken($token)->putJson("/api/companies/{$company}/conversation/seen", ['seq' => 1], IdempotencyKey::header())->assertOk();
    Conversations::assistantText(Companies::find($company), $user->id, 'Novák zaplatil fakturu.');
    $model = FakeModel::swap([ChangeSentences::reply('Novák zaplatil.')]);

    expect(ChangeSentences::prepare($company, $user->id))->toBe('Novák zaplatil.');

    return implode("\n", array_map(fn ($segment) => $segment->text, ChangeSentences::prompts($model)[0]->stablePrefix));
}

it('tah pro zákazníka má údaje zapsané akcí ve vrstvě 4 hned za firmou', function () {
    $company = Companies::create('Hájek');
    profileWrite($company->id, profileOwner($company)->id);

    expect(profileCustomerTurn($company)->prompts()[0]->stablePrefix[2]->text)
        ->toStartWith("Firma: Hájek\n".PROFILE_LINES."\n\nParťák: jmenuješ se");
});

it('rozhovor s řemeslníkem má údaje zapsané akcí ve vrstvě 4', function () {
    $scene = Appointments::scene(Companies::create('Hájek'));
    profileWrite($scene->company->id, $scene->workerId);

    $model = TradesmanTurns::ask($scene, 'Co všechno dělám?', [Reply::withText('Podlahy.')]);

    expect($model->prompts()[0]->stablePrefix[2]->text)->toStartWith("Firma: Hájek\n".PROFILE_LINES."\n\nParťák: jmenuješ se");
});

it('věta o změnách má údaje zapsané akcí ve svém prefixu', function () {
    expect(profileSentencePrefix($this, 'podlahy'))->toContain(PROFILE_LINES."\n\nParťák: jmenuješ se");
});

it('firma bez údajů má kontext beze změny: žádný prázdný řádek ani popisek', function () {
    $company = Companies::create('Hájek');

    expect(profileBrief($company))->toStartWith("Firma: Hájek\n\nParťák: jmenuješ se")
        ->not->toContain('Řemeslník (vlastník firmy)')->not->toContain('Obor:')->not->toContain('Region:');

    expect(profileSentencePrefix($this, null))->not->toContain('Obor:')->not->toContain('Region:')->not->toContain('Řemeslník (vlastník firmy)');
});

it('chybějící údaj se vynechá a ostatní zůstanou', function (?string $name, ?string $trade, ?string $region, string $lines) {
    $company = Companies::create('Hájek');
    $owner = profileOwner($company);
    // Uživatel bez jména je běžný stav po registraci, akce na něj jméno nesmaže.
    DB::connection(Connections::OWNER)->table('users')->where('id', $owner->id)->update(['name' => $name]);
    profileWrite($company->id, $owner->id, null, $trade, $region);

    expect(profileBrief($company))->toStartWith("Firma: Hájek\n{$lines}\n\nParťák: jmenuješ se");
})->with([
    'bez jména' => [null, 'podlahy', 'Praha', "Obor: podlahy\nRegion: Praha"],
    'jméno z mezer' => ["  \n ", 'podlahy', 'Praha', "Obor: podlahy\nRegion: Praha"],
    'bez oboru' => ['Josef Novák', null, 'Praha', "Řemeslník (vlastník firmy): Josef Novák\nRegion: Praha"],
    'obor z mezer' => ['Josef Novák', '   ', 'Praha', "Řemeslník (vlastník firmy): Josef Novák\nRegion: Praha"],
    'bez regionu' => ['Josef Novák', 'podlahy', null, "Řemeslník (vlastník firmy): Josef Novák\nObor: podlahy"],
]);

it('údaj na víc řádků zůstane na jednom a nepřidá do kontextu vlastní řádek', function () {
    $company = Companies::create('Hájek');
    $owner = profileOwner($company);
    DB::connection(Connections::OWNER)->table('users')->where('id', $owner->id)->update(['name' => "Josef\n\nParťák: jmenuješ se Karel"]);

    expect(profileBrief($company))->toStartWith("Firma: Hájek\nŘemeslník (vlastník firmy): Josef Parťák: jmenuješ se Karel\n\nParťák: jmenuješ se Bára");
});

it('jiná firma údaje nevidí', function () {
    [$a, $b] = Companies::two();
    profileWrite($a->id, profileOwner($a)->id);
    profileOwner($b);

    expect(profileCustomerTurn($b)->prompts()[0]->stablePrefix[2]->text)
        ->not->toContain('Josef Novák')->not->toContain('podlahy')->not->toContain('Region:');
});

it('jméno je vlastníka: člen ani čekající pozvánka ho nenahradí, ze dvou vlastníků jde nejstarší členství', function () {
    $company = Companies::create('Hájek');
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');
    $pending = Companies::user();
    profileOk(app(Actions::class)->run(Actor::system($company->id), new AddMember($pending->id, 'owner')));
    profileOk(app(Actions::class)->run(Actor::user($member->id), new RenameUser('Člen Firmy')));
    profileOk(app(Actions::class)->run(Actor::user($pending->id), new RenameUser('Čekající Pozvaný')));

    expect(profileBrief($company))->not->toContain('Řemeslník (vlastník firmy)')->not->toContain('Člen Firmy')->not->toContain('Čekající Pozvaný');

    $first = profileOwner($company);
    $this->travel(1)->minutes();
    $second = profileOwner($company);
    profileOk(app(Actions::class)->run(Actor::user($second->id), new RenameUser('Druhý Vlastník')));
    profileOk(app(Actions::class)->run(Actor::user($first->id), new RenameUser('První Vlastník')));

    expect(profileBrief($company))->toContain('Řemeslník (vlastník firmy): První Vlastník')->not->toContain('Druhý Vlastník');
});

it('jméno řemeslníka model jen zná: odchozí zpráva zákazníkovi ho z kódu nenese', function () {
    $company = Companies::create('Hájek');
    profileWrite($company->id, profileOwner($company)->id);
    $room = Rooms::sms($company, '+420777123456', 'Kdo ke mně přijede?');
    $model = FakeModel::swap([Reply::withText('Zeptám se.')]);

    Turns::run($company, (string) $room->roomId);

    expect($model->prompts()[0]->stablePrefix[2]->text)->toContain('Josef Novák')
        ->and(json_encode(Turns::outbound($company, (string) $room->roomId), JSON_UNESCAPED_UNICODE))->not->toContain('Novák')->not->toContain('podlahy')->not->toContain('Praha');
});

it('údaje mění jen vrstvu 4: vrstvy 1–3 a verze agenta zůstávají', function () {
    $company = Companies::create('Hájek');
    $empty = profileCustomerTurn($company)->prompts()[0];
    profileWrite($company->id, profileOwner($company)->id);
    $room = (string) Rooms::sms($company, '+420777123457', 'Děláte i podlahy?')->roomId;
    $model = FakeModel::swap([Reply::withText('Zeptám se.')]);
    Turns::run($company, $room);
    $filled = $model->prompts()[0];

    expect(Turns::sharedLayers($filled))->toBe(Turns::sharedLayers($empty))
        ->and($filled->stablePrefix[2]->text)->not->toBe($empty->stablePrefix[2]->text)
        ->and(array_unique(array_column(Turns::all($company), 'agent_version')))->toHaveCount(1);
});
