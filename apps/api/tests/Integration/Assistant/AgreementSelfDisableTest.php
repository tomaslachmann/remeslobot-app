<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Rejections\AnnounceDisabledAgreement;
use App\Domain\Assistant\Rejections\DisableRejectedAgreement;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Actions\DisableRule;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Rule;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleVersion;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\DatabaseClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Risk\RemoveMembership;
use Tests\Support\Rooms;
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
 * | `agreement_id`, které neplatí (cizí, ukončená, nesmysl, dohoda jiného člověka) | karta vznikne, odkaz se nezapíše |
 * | myšlení nad zakázkou, karta nad místností, odkaz na dohodu rozsahu zakázky | karta nese verzi, po třech zahozeních vypnutá (review #2090 S1) |
 * | myšlení nad zakázkou, odkaz na dohodu jiné zakázky | odkaz se nezapíše |
 * | myšlení nad firmou, odkaz na dohodu firmy | karta nese verzi, složka `company` |
 * | tři zahozené karty s odkazem na dohodu jiného člověka | jeho dohoda platí dál (review #2090 S1) |
 * | třetí zahozený krok téže volné dohody za sebou | dohoda `disabled_auto`, ve složce není, jedna zpráva v rozhovoru toho, kdo zahodil; v místnosti zákazníka nic |
 * | třetí „ne“, které řemeslník sám dal v noci (22–6) | dohoda vypnutá hned a zpráva hned, jednou (#2497) |
 * | k třetímu „ne“ se Bára v noci dostala až po hodině (výpadek) | dohoda vypnutá, zpráva jednou v 6:00 (#2480, #2497) |
 * | totéž, kdyby třetí „ne“ dala dohoda (preventivní pojistka, dohoda dnes dává jen souhlas) | dohoda vypnutá, zpráva jednou v 6:00 (#2497) |
 * | táž dohoda do rána potvrzená znovu | zpráva nepřijde (review #2485 S1) |
 * | odložená zpráva se spustí až v další noci (výpadek) | nic, přijde jednou v 6:00 |
 * | odložená zpráva selže po všech pokusech | nová řada za hodinu, jen ve dne |
 * | kdo třetí krok zahodil, už není člen | zpráva v rozhovoru nejstaršího vlastníka |
 * | dva zahozené, schválený, zahozený | dohoda platí dál |
 * | zahozený, stažený Bárou, zahozený, zahozený | vypnutá (stažení řadu nepřeruší ani neprodlouží) |
 * | stažený, stažený Bárou, zahozený | dohoda platí dál (stažení se nepočítá za zahození) |
 * | tři zahozené kroky s odkazem na tón nebo na zákaz (nikdy nezahajuj) | dohoda platí dál (jen volné věty, ADR 0044); odkaz na zákaz se nezapíše, mezi dohodami složky není (#56) |
 * | samovypnutí z jiného aktéra než systému | `system_only` |
 * | „chci ji zpátky“ po vypnutí | Bára zprávu vidí a navrhne dohodu znovu, po souhlasu platí; zahozené kroky se počítají od nuly |
 * | dohoda mezitím změněná (nová verze) | zahozené kroky staré verze ji nevypnou |
 * | zahozené kroky jiné dohody a bez dohody mezi nimi | řadu dohody neprodlouží |
 * | čtvrtý zahozený krok, událost znovu | žádná druhá zpráva |
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    DatabaseClock::reset();
});

beforeEach(function () {
    // Den, ať zpráva o vypnutí nečeká na ráno; čas stojí, posouvá ho každá karta (`selfDisableDecide()`).
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    Proposals::registerTestModules();
    app(EventConsumers::class)->run();
});

/**
 * Nová karta nad místností `$room`, která vznikla podle verze dohody `$version` viděné ve složce `$folder` (`[typ, id]`
 * subjektu tahu; bez ní složka karty).
 *
 * @param  array{string, string}|null  $folder
 */
function selfDisableCard(Company $company, string $room, ?string $version, ?array $folder = null): string
{
    static $number = 0;
    $made = Proposals::make('approval', ['text' => 'Připomenout Novákovi nabídku č. '.++$number.'?', 'command' => ['type' => 'test_command', 'input' => []]], $room);

    return Proposals::id(Proposals::send($company, new RaiseProposal($made->type, $made->subjectType, $made->subjectId, $made->payload, $made->idempotencyKey,
        turnId: $made->turnId, toolCallId: $made->toolCallId, agentVersion: $made->agentVersion, ruleVersionId: $version,
        ruleSubjectType: $folder[0] ?? null, ruleSubjectId: $folder[1] ?? null, about: $made->about)));
}

/**
 * Řemeslník `$userId` (bez něj nový člen) zahodí (`decline`) nebo schválí novou kartu ({@see selfDisableCard()});
 * `withdraw` ji stáhne Bára sama (realita se změnila), ne člověk.
 *
 * @param  array{string, string}|null  $folder
 */
function selfDisableDecide(Company $company, string $room, ?string $version, string $decision = 'decline', ?string $userId = null, ?array $folder = null): string
{
    test()->travel(1)->seconds();
    $card = selfDisableCard($company, $room, $version, $folder);
    $decision === 'withdraw'
        ? expect(app(Actions::class)->run(Actor::assistant($company->id), new WithdrawProposal($card), "withdraw:{$card}")->ok())->toBeTrue()
        : Proposals::answer($company, $userId ?? Proposals::tradesman($company), $card, ['decision' => $decision]);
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

/** @return list<string> subjekty zpráv řemeslníkovi (`typ:id`) */
function selfDisableNoticeSubjects(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'notice')->get()->map(fn (Proposal $card) => "{$card->subject_type}:{$card->subject_id}")->all());
}

/** Co v místnosti zákazníka je: karty nad ní a zprávy. @return array{int, int} */
function selfDisableRoomContents(Company $company, string $room): array
{
    return CompanyContext::run($company->id, fn () => [
        Proposal::query()->where('subject_type', 'room')->where('subject_id', $room)->count(),
        DB::table('room_messages')->where('room_id', $room)->count(),
    ]);
}

/**
 * Myslící tah nad místností (nebo nad `$subject`, `[typ, id]`), který pošle „ozvu se do …“ s odkazem `$agreement`; vrátí
 * karty z tahu (karta šablony je vždy nad místností).
 *
 * @param  array{string, string}|null  $subject
 * @return list<Proposal>
 */
function selfDisableTurn(Appointments $scene, string $room, string $appointment, ?string $agreement, ?array $subject = null): array
{
    [$type, $id] = $subject ?? ['room', $room];
    CompanyActions::run($scene->company, new RecordCue($type, $id, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => StillConfirmingTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]], ToolRun::AGREEMENT => $agreement], id: 'call_card'), ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($scene->company->id, $type, $id, AssistantMode::Watcher);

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
        // Platná dohoda, ale jiného člověka: ve složce téhle místnosti není (review #2090 S1).
        'jiný člověk' => Rules::id(Rules::agree($scene->company, 'free', 'person', selfDisableOtherPerson($scene->company), 'Panu Dvořákovi piš jen e-mailem.')),
    };
    // Model si odkaz vymyslí, nebo ho má ze starší složky: přesně tohle má kód odmítnout.
    BlindFake::knows($agreement, 'neplatný odkaz na dohodu, který kód nemá zapsat');

    $cards = selfDisableTurn($scene, $room, $appointment, $agreement);

    expect($cards)->toHaveCount(1)->and($cards[0]->rule_version_id)->toBeNull();
})->with(['nesmysl', 'neexistuje', 'cizí firma', 'nahrazená', 'jiný člověk']);

// Karta šablony stojí nad místností i v tahu nad zakázkou; odkaz se ověřuje proti složce tahu, kde Bára dohodu viděla.
it('dohoda rozsahu zakázky z myšlení nad zakázkou se zapíše a po třech zahozeních vypne (review #2090 S1)', function () {
    [$scene, $room, $appointment] = selfDisableScene();
    $version = Rules::id(Rules::agree($scene->company, 'free', 'job', $scene->jobId, 'U téhle zakázky zákazníkovi dej vědět, že se ozveš.'));
    $job = ['job', $scene->jobId];

    $cards = selfDisableTurn($scene, $room, $appointment, $version, $job);

    expect($cards)->toHaveCount(1)
        ->and($cards[0]->subject_type)->toBe('room')
        ->and($cards[0]->rule_version_id)->toBe($version)
        ->and(Dossiers::agreements($scene->company, 'job', $scene->jobId))->toContain("- id {$version} (");
    // Čas scény stojí: bez posunu by konec platnosti verze padl na její začátek (prázdné okno).
    test()->travel(1)->minutes();
    Proposals::answer($scene->company, $scene->workerId, $cards[0]->id, ['decision' => 'decline']);
    Turns::drainEvents();
    selfDisableDecide($scene->company, $room, $version, userId: $scene->workerId, folder: $job);
    expect(selfDisableState($scene->company, $version))->toBe(RuleState::Active);

    selfDisableDecide($scene->company, $room, $version, userId: $scene->workerId, folder: $job);

    expect(selfDisableState($scene->company, $version))->toBe(RuleState::DisabledAuto)
        ->and(selfDisableNoticeSubjects($scene->company))->toBe(["conversation:{$scene->workerId}"]);
});

it('odkaz na dohodu jiné zakázky z myšlení nad zakázkou se nezapíše', function () {
    [$scene, $room, $appointment] = selfDisableScene();
    $other = Rules::id(Rules::agree($scene->company, 'free', 'job', Jobs::create($scene->company, $scene->customerId, 'Kuchyň Nováková'), 'U kuchyně piš jen e-mailem.'));
    BlindFake::knows($other, 'odkaz na dohodu jiné zakázky, který kód nemá zapsat');

    $cards = selfDisableTurn($scene, $room, $appointment, $other, ['job', $scene->jobId]);

    expect($cards)->toHaveCount(1)->and($cards[0]->rule_version_id)->toBeNull();
});

// Složka tahu bez subjektu karty stejného jména (myšlení nad firmou): odkaz se ověří přímo proti ní.
it('karta z myšlení nad firmou nese odkaz na dohodu ze složky firmy', function () {
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $version = Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));

    $card = selfDisableCard($company, $room, $version, ['company', $company->id]);

    expect(Proposals::load($company, $card)->rule_version_id)->toBe($version)
        ->and(Proposals::load($company, $card)->citedIn()?->type)->toBe('company');
});

it('třetí zahozený krok volné dohody ji vypne a řemeslník dostane jednu zprávu', function () {
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $version = Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));

    selfDisableDecide($company, $room, $version);
    selfDisableDecide($company, $room, $version);
    // Třetí zahodí člen, který přibyl až teď: zprávu dostane on, ne nejstarší vlastník.
    $decider = Proposals::tradesman($company);
    expect(selfDisableState($company, $version))->toBe(RuleState::Active)->and(selfDisableNotices($company))->toBe([]);
    $roomBefore = selfDisableRoomContents($company, $room);

    $third = selfDisableDecide($company, $room, $version, userId: $decider);

    expect(selfDisableState($company, $version))->toBe(RuleState::DisabledAuto)
        ->and(selfDisableNotices($company))->toBe([sprintf(AnnounceDisabledAgreement::TEXT[0][0], 'Nabídky urguj po pěti dnech')])
        // Zpráva je v rozhovoru toho, kdo třetí krok zahodil; v místnosti zákazníka nepřibude nic (review #2090 S4).
        ->and(selfDisableNoticeSubjects($company))->toBe(["conversation:{$decider}"])
        ->and(selfDisableRoomContents($company, $room))->toBe([$roomBefore[0] + 1, $roomBefore[1]])
        ->and(Dossiers::agreements($company, 'room', $room))->not->toContain('Nabídky urguj');

    // Znovu zpracovaná táž událost vyřízení ani další zahozená karta se starým odkazem druhou zprávu nepřidají.
    CompanyContext::run($company->id, fn () => app(DisableRejectedAgreement::class)->prepare(app(EventLog::class)->latestOf(ProposalSettled::class, [$third])[$third]));
    selfDisableDecide($company, $room, $version);
    expect(selfDisableNotices($company))->toHaveCount(1)
        ->and(CompanyActions::events($company, 'rule.ended'))->toHaveCount(1)
        // Samovypnutá dohoda už skončila, nezměnila se (review #2090 L5).
        ->and(CompanyActions::run($company, new EndRule($version), actor: Actor::tradesman($company->id, $decider))->data['code'] ?? null)->toBe('rule_already_ended');
    // Jen v aplikaci, telefon nezabzučí (zakladatel 31. 12. 2026, #2539).
    expect(CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'notice')->pluck('inform')->all()))->toBe([Inform::Quiet]);
});

/**
 * Dohoda, která se vypnula ve chvíli `$at`: třetí „ne“ dal řemeslník `$decider` o `$minutes` minut dřív, víc než 60 je
 * výpadek konzumenta. `$byAgreement`: „ne“ za něj dala dohoda; to dnes nenastane, znak se
 * proto dopisuje do databáze a test hlídá jen pojistku. Odložená zpráva zůstane ve falešné frontě.
 *
 * @return array{Company, string, string} firma, verze a řemeslník
 */
function selfDisabledAt(string $at, int $minutes = 61, bool $byAgreement = false): array
{
    Queue::fake([RunAssistantTurn::class, AnnounceDisabledAgreement::class]);
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $version = Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));
    $decider = Proposals::tradesman($company);
    selfDisableDecide($company, $room, $version, userId: $decider);
    selfDisableDecide($company, $room, $version, userId: $decider);
    DatabaseClock::freeze(Appointments::at($at)->subMinutes($minutes));
    test()->travelTo(Appointments::at($at)->subMinutes($minutes));
    $third = selfDisableCard($company, $room, $version);
    Proposals::answer($company, $decider, $third, ['decision' => 'decline']);
    if ($byAgreement) {
        // Znak, který vedle odpovědi zapisuje `Decisions::answerByAgreement()`.
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $third)->update(['answer' => json_encode(['decision' => 'decline', Answer::BY_AGREEMENT => true])]);
    }
    test()->travelTo(Appointments::at($at));
    Turns::drainEvents();
    expect(selfDisableState($company, $version))->toBe(RuleState::DisabledAuto);

    return [$company, $version, $decider];
}

it('třetí „ne“, které řemeslník sám dal v noci, dohodu vypne a zpráva o tom přijde hned, bez fronty a jednou', function (string $at, int $minutes) {
    [$company, , $decider] = selfDisabledAt($at, $minutes);

    expect(selfDisableNotices($company))->toBe([sprintf(AnnounceDisabledAgreement::TEXT[0][0], 'Nabídky urguj po pěti dnech')])
        ->and(selfDisableNoticeSubjects($company))->toBe(["conversation:{$decider}"]);
    Queue::assertNotPushed(AnnounceDisabledAgreement::class);
})->with(['23:00' => ['2026-11-09 23:00', 0], '5:59' => ['2026-11-10 05:59', 0], 'do hodiny od „ne“' => ['2026-11-09 23:59', 59]]);

it('vypnutí v noci, které není reakcí na právě dané „ne“ řemeslníka: zpráva počká do 6:00 a přijde jednou', function (string $at, int $minutes, bool $byAgreement) {
    [$company, , $decider] = selfDisabledAt($at, $minutes, $byAgreement);

    expect(selfDisableNotices($company))->toBe([]);
    $notice = Queue::pushed(AnnounceDisabledAgreement::class)->sole();
    expect($notice->delay->equalTo(Appointments::at('2026-11-10 06:00')))->toBeTrue();

    test()->travelTo(Appointments::at('2026-11-10 06:00'));
    app()->call([$notice, 'handle']);
    app()->call([$notice, 'handle']);
    expect(selfDisableNotices($company))->toBe([sprintf(AnnounceDisabledAgreement::TEXT[0][0], 'Nabídky urguj po pěti dnech')])
        ->and(selfDisableNoticeSubjects($company))->toBe(["conversation:{$decider}"]);
})->with([
    'výpadek, 22:00' => ['2026-11-09 22:00', 61, false],
    'výpadek, 5:59' => ['2026-11-10 05:59', 61, false],
    'hodina od „ne“' => ['2026-11-10 00:00', 60, false],
    'odpověď dohody (preventivní pojistka)' => ['2026-11-09 23:00', 0, true],
]);

it('vypnutí na hranici dne: zpráva přijde hned, bez fronty, i když „ne“ padlo dávno', function (string $at) {
    [$company] = selfDisabledAt($at);

    expect(selfDisableNotices($company))->toHaveCount(1);
    Queue::assertNotPushed(AnnounceDisabledAgreement::class);
})->with(['21:59' => '2026-11-09 21:59', '6:00' => '2026-11-10 06:00']);

// Worker po výpadku nebo řada pokusů, která začala těsně před 22:00 (review #2485 kolo 2 L2).
it('odložená zpráva, která se spustí až v další noci, nic nepošle a přijde jednou ráno', function () {
    [$company] = selfDisabledAt('2026-11-09 23:00');
    $late = Queue::pushed(AnnounceDisabledAgreement::class)->sole();

    test()->travelTo(Appointments::at('2026-11-10 23:10'));
    app()->call([$late, 'handle']);

    expect(selfDisableNotices($company))->toBe([])
        ->and(Queue::pushed(AnnounceDisabledAgreement::class))->toHaveCount(2);
    $again = Queue::pushed(AnnounceDisabledAgreement::class)->last();
    expect($again->delay->equalTo(Appointments::at('2026-11-11 06:00')))->toBeTrue();

    test()->travelTo(Appointments::at('2026-11-11 06:00'));
    app()->call([$again, 'handle']);
    expect(selfDisableNotices($company))->toHaveCount(1);
});

// Znovu potvrzená dohoda je nová dohoda, vypnutá verze zůstává `disabled_auto`; rozhoduje druh, rozsah a věta.
it('dohoda potvrzená do rána znovu: zpráva o vypnutí by nebyla pravda a nepřijde', function (string $scope, string $sentence, int $notices) {
    [$company, $version] = selfDisabledAt('2026-11-09 23:00');
    test()->travelTo(Appointments::at('2026-11-09 23:30'));
    Rules::agree($company, 'free', $scope, $scope === 'company' ? null : selfDisableOtherPerson($company), $sentence);

    test()->travelTo(Appointments::at('2026-11-10 06:00'));
    app()->call([Queue::pushed(AnnounceDisabledAgreement::class)->sole(), 'handle']);

    expect(selfDisableState($company, $version))->toBe(RuleState::DisabledAuto)
        ->and(selfDisableNotices($company))->toHaveCount($notices);
})->with([
    'táž věta' => ['company', 'Nabídky urguj po pěti dnech.', 0],
    'jiná věta' => ['company', 'Po dokončení pošli poděkování.', 1],
    'táž věta jen pro jednoho člověka' => ['person', 'Nabídky urguj po pěti dnech.', 1],
]);

it('zpráva, která ráno po všech pokusech selže, se zkusí znovu za hodinu, a v noci zase až ráno', function (string $failedAt, string $retryAt) {
    [$company, $version] = selfDisabledAt('2026-11-09 23:00');
    $notice = Queue::pushed(AnnounceDisabledAgreement::class)->sole();
    test()->travelTo(Appointments::at($failedAt));

    $notice->failed(new RuntimeException('výpadek'));

    $again = Queue::pushed(AnnounceDisabledAgreement::class)->last();
    expect(Queue::pushed(AnnounceDisabledAgreement::class))->toHaveCount(2)
        ->and([$again->companyId, $again->declinedId, $again->ruleVersionId])->toBe([$company->id, $notice->declinedId, $version])
        ->and($again->delay->equalTo(Appointments::at($retryAt)))->toBeTrue();
})->with([
    've dne' => ['2026-11-10 06:21', '2026-11-10 07:21'],
    'večer' => ['2026-11-10 21:30', '2026-11-11 06:00'],
]);

it('kdo třetí krok zahodil a už není člen, místo něj zprávu dostane nejstarší vlastník', function () {
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $owner = Proposals::tradesman($company);
    $version = Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));
    selfDisableDecide($company, $room, $version, userId: $owner);
    selfDisableDecide($company, $room, $version, userId: $owner);
    $decider = Proposals::tradesman($company);
    $third = selfDisableCard($company, $room, $version);
    Proposals::answer($company, $decider, $third, ['decision' => 'decline']);

    CompanyActions::run($company, new RemoveMembership($decider));
    Turns::drainEvents();

    $eldest = CompanyContext::run($company->id, fn () => Membership::eldestOwner($company->id));
    expect(selfDisableState($company, $version))->toBe(RuleState::DisabledAuto)
        ->and($eldest)->not->toBeNull()->not->toBe($decider)
        ->and(selfDisableNoticeSubjects($company))->toBe(["conversation:{$eldest}"]);
});

it('tři zahozené karty s odkazem na dohodu jiného člověka ji nevypnou a odkaz se nezapíše', function () {
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $other = Rules::id(Rules::agree($company, 'free', 'person', selfDisableOtherPerson($company), 'Panu Dvořákovi vykej.'));

    $cards = array_map(fn () => selfDisableDecide($company, $room, $other), range(1, 3));

    expect(selfDisableState($company, $other))->toBe(RuleState::Active)
        ->and(selfDisableNotices($company))->toBe([])
        ->and(array_map(fn (string $card) => Proposals::load($company, $card)->rule_version_id, $cards))->toBe([null, null, null]);
});

it('stažení Bárou řadu nepřeruší ani neprodlouží', function (array $decisions, RuleState $state) {
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $version = Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));

    foreach ($decisions as $decision) {
        selfDisableDecide($company, $room, $version, $decision);
    }

    expect(selfDisableState($company, $version))->toBe($state);
})->with([
    'zahozený, stažený, zahozený, zahozený' => [['decline', 'withdraw', 'decline', 'decline'], RuleState::DisabledAuto],
    'stažený, stažený, zahozený' => [['withdraw', 'withdraw', 'decline'], RuleState::Active],
]);

it('schválený krok řadu přeruší', function () {
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $version = Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));

    foreach (['decline', 'decline', 'approve', 'decline'] as $decision) {
        selfDisableDecide($company, $room, $version, $decision);
    }

    expect(selfDisableState($company, $version))->toBe(RuleState::Active)->and(selfDisableNotices($company))->toBe([]);
});

it('jiná než volná dohoda se sama nevypne nikdy', function (string $kind) {
    $company = Companies::create('Truhlářství Novák');
    $room = Proposals::room($company);
    $customer = (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
    $version = Rules::id($kind === 'tone'
        ? Rules::agree($company, 'tone', 'person', $customer, 'Panu Novákovi vykej.')
        : Rules::agree($company, 'never_initiate', 'person', $customer, Rules::COMPOSED, ['forbids' => true]));

    $cards = array_map(fn () => selfDisableDecide($company, $room, $version), range(1, 3));

    expect(Proposals::load($company, $cards[2])->rule_version_id)->toBe($kind === 'tone' ? $version : null)
        ->and(selfDisableState($company, $version))->toBe(RuleState::Active)
        ->and(selfDisableNotices($company))->toBe([]);
})->with(['never_initiate', 'tone']);

it('samovypnutí smí jen systém', function () {
    $company = Companies::create('Truhlářství Novák');
    $version = Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));

    $result = CompanyActions::run($company, new DisableRule($version), actor: Actor::tradesman($company->id, Proposals::tradesman($company)));

    expect($result->ok())->toBeFalse()
        ->and($result->data['code'] ?? null)->toBe('system_only')
        ->and(selfDisableState($company, $version))->toBe(RuleState::Active);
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

// Cesta zpět (review #2090 S4): „stačí říct“ v rozhovoru s Bárou. Bára zprávu o vypnutí vidí mezi nedávnými oznámeními
// a navrhne dohodu znovu (`propose_rule`); platí po souhlasu kartou jako každá dohoda. Že to model udělá, měří eval.
it('po vypnutí stačí Báře říct a dohoda po souhlasu zase platí', function () {
    TradesmanTurns::install();
    $scene = Appointments::scene();
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
    $sentence = 'Nabídky urguj po pěti dnech.';
    $version = Rules::id(Rules::agree($scene->company, 'free', 'company', null, $sentence));
    foreach (range(1, 3) as $_) {
        selfDisableDecide($scene->company, $room, $version, userId: $scene->workerId);
    }
    expect(selfDisableState($scene->company, $version))->toBe(RuleState::DisabledAuto);

    $model = TradesmanTurns::ask($scene, 'Tu dohodu o urgování nabídek chci zpátky.', [
        fn (Prompt $prompt) => str_contains($prompt->system, 'Přestávám se řídit dohodou „Nabídky urguj po pěti dnech“')
            ? Reply::withToolCall(ProposeRuleTool::NAME, ['kind' => 'free', 'sentence' => $sentence, 'scope' => 'company', 'about_price_or_discount' => false], id: 'call_rule')
            : Reply::withText('O žádné vypnuté dohodě nevím.'),
        Reply::withText('Potvrď to na kartě a budu se tím zase řídit.'),
    ]);
    Turns::drainEvents();
    $card = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('subject_type', 'conversation')->where('type', '!=', 'notice')->sole());
    Proposals::answer($scene->company, $scene->workerId, $card->id, ['decision' => 'approve']);
    Turns::drainEvents();

    expect($model->prompts())->not->toBeEmpty()
        ->and(Dossiers::agreements($scene->company, 'room', $room))->toContain($sentence);

    // Znovu zapnutá dohoda je nová verze a zahozené kroky se počítají od nuly (review #2090 L-B, rozhodnutí Z2).
    $again = (string) CompanyContext::run($scene->company->id, fn () => RuleVersion::query()->where('kind', 'free')->where('id', '!=', $version)->sole()->id);
    selfDisableDecide($scene->company, $room, $again, userId: $scene->workerId);
    selfDisableDecide($scene->company, $room, $again, userId: $scene->workerId);
    expect(selfDisableState($scene->company, $again))->toBe(RuleState::Active)
        ->and(selfDisableNotices($scene->company))->toHaveCount(1);
});

/** Jiný člověk firmy (vlastní místnost), jehož dohoda se místnosti testu netýká. */
function selfDisableOtherPerson(Company $company): string
{
    $room = (string) Rooms::sms($company, '+420602987654', 'Dobrý den.')->roomId;

    return (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));
}
