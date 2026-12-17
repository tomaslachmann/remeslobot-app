<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Rejections\DisableRejectedAgreement;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Rule;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleVersion;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rules;

/*
 * Krok říká, podle které dohody vznikl, a samovypnutí dohody (#1219, ADR 0044; zakladatel 4. 11. 2026: „Ponechat“,
 * „Jen volné věty (Doporučeno)“). Šev 3 s fake modelem pro odkaz z myšlení, šev 1 (konzumenti logu) pro samovypnutí.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dohoda ve složce myšlení | řádek nese ID verze (`- id …`) |
 * | karta z myšlení s `agreement_id` platné verze | karta nese verzi dohody |
 * | `agreement_id`, které neplatí (cizí, ukončená, nesmysl) | karta vznikne, odkaz se nezapíše |
 * | třetí zahozený krok téže volné dohody za sebou | dohoda `disabled_auto`, ve složce není, řemeslník jedna zpráva |
 * | dva zahozené, schválený, zahozený | dohoda platí dál |
 * | tři zahozené kroky vynucené dohody (nikdy nezahajuj) | dohoda platí dál (vynucené se nevypínají) |
 * | dohoda mezitím změněná (nová verze) | zahozené kroky staré verze ji nevypnou |
 * | zahozené kroky jiné dohody a bez dohody mezi nimi | řadu dohody neprodlouží |
 * | čtvrtý zahozený krok, událost znovu | žádná druhá zpráva |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class]);
    Proposals::registerTestModules();
    app(EventConsumers::class)->run();
});

/** Řemeslník zahodí (`decline`) nebo schválí novou kartu, která vznikla podle verze dohody `$version`. */
function selfDisableDecide(Company $company, string $room, ?string $version, string $decision = 'decline'): string
{
    static $number = 0;
    $made = Proposals::make('approval', ['text' => 'Připomenout Novákovi nabídku č. '.++$number.'?', 'command' => ['type' => 'test_command', 'input' => []]], $room);
    $card = Proposals::id(Proposals::send($company, new RaiseProposal($made->type, $made->subjectType, $made->subjectId, $made->payload, $made->idempotencyKey,
        turnId: $made->turnId, toolCallId: $made->toolCallId, agentVersion: $made->agentVersion, ruleVersionId: $version)));
    Proposals::answer($company, Proposals::tradesman($company), $card, ['decision' => $decision]);
    Turns::drainEvents();

    return $card;
}

function selfDisableState(Company $company, string $version): RuleState
{
    return CompanyContext::run($company->id, fn () => Rule::query()->findOrFail(RuleVersion::query()->findOrFail($version)->rule_id)->state);
}

/** @return list<string> texty zpráv řemeslníkovi */
function selfDisableNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'notice')->orderBy('created_at')->get()->map(fn (Proposal $card) => $card->payload['text'])->all());
}

/** Myslící tah nad místností, který pošle „ozvu se do …“ s odkazem `$agreement`; vrátí karty z tahu. @return list<Proposal> */
function selfDisableTurn(Appointments $scene, string $room, string $appointment, ?string $agreement): array
{
    CompanyActions::run($scene->company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => StillConfirmingTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]], ToolRun::AGREEMENT => $agreement], id: 'call_card'), ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($scene->company->id, 'room', $room, AssistantMode::Watcher);

    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->whereNotNull('turn_id')->where('type', 'approval')->get()->all());
}

/** @return array{Appointments, string, string} scéna, místnost zákazníka a termín, který si podržel */
function selfDisableScene(): array
{
    test()->travelTo(Appointments::at('2026-11-09 10:00'));
    RecordingOutbound::reset();
    GrantedAreas::install();
    $scene = Appointments::scene();
    $appointment = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));

    return [$scene, (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId)), $appointment];
}

it('karta z myšlení s odkazem na platnou dohodu nese její verzi a dohoda je ve složce s ID', function () {
    [$scene, $room, $appointment] = selfDisableScene();
    $version = Rules::id(Rules::agree($scene->company, 'free', 'company', null, 'Zákazníkům, co čekají na termín, dej vědět, že se ozveš.'));

    $cards = selfDisableTurn($scene, $room, $appointment, $version);

    expect($cards)->toHaveCount(1)
        ->and($cards[0]->rule_version_id)->toBe($version)
        ->and(Dossiers::agreements($scene->company, 'room', $room))->toContain("- id {$version} (");
});

it('odkaz, který neplatí, kartu nezastaví a nezapíše se', function (string $what) {
    [$scene, $room, $appointment] = selfDisableScene();
    $version = Rules::id(Rules::agree($scene->company, 'free', 'company', null, 'Zákazníkům dej vědět, že se ozveš.'));
    if ($what === 'nahrazená') {
        test()->travel(1)->minutes();
        Rules::agree($scene->company, 'free', 'company', null, 'Zákazníkům dej vědět hned.', supersedes: $version);
    }
    $agreement = match ($what) {
        'nesmysl' => 'dohoda-1',
        'neexistuje' => (string) Str::uuid7(),
        'cizí firma' => Rules::id(Rules::agree(Companies::create('Jiná firma'), 'free', 'company', null, 'Cizí dohoda.')),
        'nahrazená' => $version,
    };
    // Model si odkaz vymyslí, nebo ho má ze starší složky: přesně tohle má kód odmítnout.
    BlindFake::knows($agreement, 'neplatný odkaz na dohodu, který kód nemá zapsat');

    $cards = selfDisableTurn($scene, $room, $appointment, $agreement);

    expect($cards)->toHaveCount(1)->and($cards[0]->rule_version_id)->toBeNull();
})->with(['nesmysl', 'neexistuje', 'cizí firma', 'nahrazená']);

it('třetí zahozený krok volné dohody ji vypne a řemeslník dostane jednu zprávu', function () {
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $version = Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));

    selfDisableDecide($company, $room, $version);
    selfDisableDecide($company, $room, $version);
    expect(selfDisableState($company, $version))->toBe(RuleState::Active)->and(selfDisableNotices($company))->toBe([]);

    selfDisableDecide($company, $room, $version);

    expect(selfDisableState($company, $version))->toBe(RuleState::DisabledAuto)
        ->and(selfDisableNotices($company))->toBe([sprintf(DisableRejectedAgreement::TEXT[0][0], 'Nabídky urguj po pěti dnech')])
        ->and(Dossiers::agreements($company, 'room', $room))->not->toContain('Nabídky urguj');

    // Další zahozená karta se starým odkazem ani znovu zpracovaná událost druhou zprávu nepřidá.
    selfDisableDecide($company, $room, $version);
    expect(selfDisableNotices($company))->toHaveCount(1);
});

it('schválený krok řadu přeruší', function () {
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $version = Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));

    foreach (['decline', 'decline', 'approve', 'decline'] as $decision) {
        selfDisableDecide($company, $room, $version, $decision);
    }

    expect(selfDisableState($company, $version))->toBe(RuleState::Active)->and(selfDisableNotices($company))->toBe([]);
});

it('vynucená dohoda se sama nevypne nikdy', function () {
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $customer = (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
    $version = Rules::id(Rules::agree($company, 'never_initiate', 'person', $customer, Rules::COMPOSED, ['forbids' => true]));

    foreach (range(1, 3) as $_) {
        selfDisableDecide($company, $room, $version);
    }

    expect(selfDisableState($company, $version))->toBe(RuleState::Active)->and(selfDisableNotices($company))->toBe([]);
});

it('zahozené kroky staré verze změněnou dohodu nevypnou', function () {
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $old = Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));
    selfDisableDecide($company, $room, $old);
    selfDisableDecide($company, $room, $old);
    $new = Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po týdnu.', supersedes: $old));

    selfDisableDecide($company, $room, $old);

    expect(selfDisableState($company, $new))->toBe(RuleState::Active)->and(selfDisableNotices($company))->toBe([]);
});

it('zahozené kroky jiné dohody a kroky bez dohody se do řady nepočítají', function () {
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $first = Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));
    $second = Rules::id(Rules::agree($company, 'free', 'company', null, 'Po dokončení pošli poděkování.'));

    selfDisableDecide($company, $room, $first);
    selfDisableDecide($company, $room, null);
    selfDisableDecide($company, $room, $second);
    selfDisableDecide($company, $room, $first);

    expect(selfDisableState($company, $first))->toBe(RuleState::Active)
        ->and(selfDisableState($company, $second))->toBe(RuleState::Active)
        ->and(selfDisableNotices($company))->toBe([]);
});
