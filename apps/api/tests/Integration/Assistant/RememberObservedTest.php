<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\Remember\Subjects\Tradesman\TradesmanSubject;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\MemoryAudience;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Memories;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Drobnost sama: „všimla jsem si“ (#1221; ADR 0044, návrh #1207 §2.5 a §3.2 U8). Bára si drobnost
 * zapíše jako to, čeho si všimla sama, s původem `observed`, v rozhovoru i v myšlení (Hlídač), bez karty.
 * Hranice podle zakladatele 21. 11. 2026 („Hranice jinde, akce volná (Recommended)“):
 *
 * | Situace | Výsledek |
 * |---|---|
 * | rozhovor s řemeslníkem, `origin: observed` | paměť s původem `observed` |
 * | Hlídač, drobnost s `origin: observed` | paměť hned, karta ani návrh nevznikne |
 * | Hlídač, `affects_customer_or_money: true` | nic se neuloží, Bára se dozví, že dohodu potvrzuje řemeslník |
 * | Hlídač bez `origin` nebo s `said` | chyba, nic se neuloží: v myšlení jí nikdo nic neřekl |
 * | Hlídač, subjekt `tradesman` | chyba, nic se neuloží: s žádným řemeslníkem nemluví |
 * | Hlídač s `replaces` na paměť od řemeslníka | chyba, nic se neuloží a stará paměť platí dál (review #1290 B1) |
 * | Hlídač, paměť o penězích | uloží se jen pro vlastníka, bez upozornění „vidí jen vlastník“: s nikým nemluví |
 * | čeho si všimla u zákazníka | zákazník to neslyší, firma ano |
 *
 * Odkaz zákazníka akce odmítne sama (MemoryWriteTest); režim zákazník nástroj nemá (RememberToolTest).
 * Model je fake: čeho si Bára všimne, měří eval. Postřeh (ObservationSource, #1216) je jiný pojem.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

const OBSERVED_LATE = 'Odpovídá až večer, přes den nebere.';

/**
 * Myslící tah nad místností zákazníka, ve kterém Hlídač zavolá `remember` a pak mlčí; vrátí výsledek pro model.
 *
 * @return array{text: string, error: bool}
 */
function noticedInThinking(Company $company, string $room, array $input): array
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(RememberTool::NAME, $input + ['kind' => 'fact', 'text' => OBSERVED_LATE, 'affects_customer_or_money' => false, 'about_money' => false], id: 'call_remember'), ReplyTurns::silent()]);
    Turns::run($company, $room, AssistantMode::Watcher);
    [[$text, $error]] = ReplyTurns::results($model);

    return ['text' => $text, 'error' => $error];
}

/** Firma s místností zákazníka: `[firma, místnost, person_id]`. */
function noticedCustomer(): array
{
    $company = Companies::create('Hájek podlahy');
    $received = Rooms::sms($company, '+420777123456', 'Dobrý den, kape mi baterie.');
    BlindFake::knows((string) $received->senderPersonId, 'zákazník místnosti z přípravy testu; složka místnosti ho nese bez ID, Hlídač by ho dohledal přes search_records, test ten krok vynechává');

    return [$company, (string) $received->roomId, (string) $received->senderPersonId];
}

/** @return list<array<string, mixed>> */
function noticedRows(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('memories')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all());
}

it('v rozhovoru s řemeslníkem si Bára drobnost zapíše jako to, čeho si všimla sama', function () {
    TradesmanTurns::install();
    $scene = Appointments::scene();
    BlindFake::knows($scene->customerId, 'zákazník scény z přípravy testu; v rozhovoru ho Bára najde přes search_records, test ten krok vynechává');

    $model = TradesmanTurns::ask($scene, 'Napiš mi, co víš o zákaznících.', [
        Reply::withToolCall(RememberTool::NAME, ['subject' => 'person', 'person_id' => $scene->customerId, 'kind' => 'fact', 'text' => OBSERVED_LATE, 'affects_customer_or_money' => false, 'about_money' => false, 'origin' => 'observed'], id: 'call_remember'),
        Reply::withText('Dobře.'),
    ]);

    expect(array_last($model->prompts()[1]->messages)->content[0]->isError)->toBeFalse()
        ->and(noticedRows($scene->company))->toHaveCount(1)
        ->and(noticedRows($scene->company)[0])->toMatchArray(['subject_type' => 'person', 'person_id' => $scene->customerId, 'origin' => 'observed', 'text' => OBSERVED_LATE]);
});

it('Hlídač si drobnost zapíše hned s původem observed: bez karty a bez návrhu', function () {
    [$company, $room, $person] = noticedCustomer();

    $result = noticedInThinking($company, $room, ['subject' => 'person', 'person_id' => $person, 'origin' => 'observed']);

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toContain(RememberTool::REMEMBERED)
        ->and(noticedRows($company))->toHaveCount(1)
        ->and(noticedRows($company)[0])->toMatchArray(['subject_type' => 'person', 'person_id' => $person, 'origin' => 'observed', 'forgotten_at' => null])
        ->and(CompanyActions::count($company, 'proposals'))->toBe(0);
});

it('co mění jednání se zákazníkem nebo peníze, si Hlídač sám nezapíše: je to dohoda pro řemeslníka', function () {
    [$company, $room, $person] = noticedCustomer();

    $result = noticedInThinking($company, $room, ['subject' => 'person', 'person_id' => $person, 'origin' => 'observed', 'affects_customer_or_money' => true]);

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toStartWith(RememberTool::AGREEMENT_IN_THINKING)
        ->and(Memories::count($company))->toBe(0)
        ->and(Memories::inputs($company, RememberMemory::class))->toBe([]);
});

it('v myšlení jí nikdo nic neřekl: bez origin nebo se said se nic neuloží', function (array $origin) {
    [$company, $room, $person] = noticedCustomer();

    $result = noticedInThinking($company, $room, ['subject' => 'person', 'person_id' => $person, ...$origin]);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toStartWith(RememberTool::OBSERVED_ONLY)
        ->and(Memories::count($company))->toBe(0);
})->with([
    'bez origin' => [[]],
    'said' => [['origin' => 'said']],
]);

it('o řemeslníkovi si Hlídač nic nezapíše: s žádným nemluví', function () {
    [$company, $room] = noticedCustomer();

    $result = noticedInThinking($company, $room, ['subject' => 'tradesman', 'origin' => 'observed']);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toStartWith(TradesmanSubject::NO_CONVERSATION)
        ->and(Memories::count($company))->toBe(0);
});

it('čeho si Bára všimla u zákazníka, zákazník neslyší, firma ano', function () {
    [$company, $room, $person] = noticedCustomer();

    noticedInThinking($company, $room, ['subject' => 'person', 'person_id' => $person, 'origin' => 'observed']);
    $heard = fn (MemoryAudience $audience) => CompanyContext::run($company->id, fn () => HeldMemories::for($audience)->pluck('text')->all());

    expect($heard(MemoryAudience::customer($person)))->toBe([])
        ->and($heard(MemoryAudience::firm()))->toBe([OBSERVED_LATE]);
});

it('v myšlení se paměť neopravuje: replaces na paměť od řemeslníka nic neuloží a stará platí dál', function () {
    [$company, $room, $person] = noticedCustomer();
    $kept = Memories::id(Memories::remember($company, 'Zvonit dvakrát.', 'person', $person));

    $result = noticedInThinking($company, $room, ['subject' => 'person', 'person_id' => $person, 'origin' => 'observed', 'replaces' => (new RecordAddress(MemoriesRecordKind::NAME, $kept))->toString()]);

    expect($result['error'])->toBeTrue()
        ->and($result['text'])->toStartWith(RememberTool::REPLACE_IN_THINKING)
        ->and(Memories::count($company))->toBe(1)
        ->and(Memories::stored($company, $kept))->toMatchArray(['text' => 'Zvonit dvakrát.', 'forgotten_at' => null]);
});

it('paměť o penězích z myšlení slyší jen vlastník a výsledek nemluví o tom, kdo ji vidí', function () {
    [$company, $room, $person] = noticedCustomer();

    $result = noticedInThinking($company, $room, ['subject' => 'person', 'person_id' => $person, 'origin' => 'observed', 'about_money' => true]);

    expect($result['error'])->toBeFalse()
        ->and($result['text'])->toContain(RememberTool::REMEMBERED)->not->toContain(RememberTool::OWNER_ONLY)
        ->and(noticedRows($company)[0])->toMatchArray(['origin' => 'observed', 'about_money' => true]);
});
