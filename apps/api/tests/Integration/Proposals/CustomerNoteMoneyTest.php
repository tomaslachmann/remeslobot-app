<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Events\EventConsumers;
use App\Domain\Memories\HeldMemories;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Proposals\Commands\RememberCustomerNote\RememberCustomerNoteCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Memories;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Poznámka od zákazníka o penězích (#989; zakladatel 11. 11. 2026: „Ano, samostatný ticket
 * (Recommended)“ k „Peníze v paměti jen majiteli (Recommended)“). Že je poznámka o penězích, řekla
 * Bára u `relay_customer_note`; příznak jde obsahem otázky „Zapamatovat / Zahodit“ až do paměti
 * s původem od zákazníka. Hranice je jediná, u posluchače paměti: takovou paměť slyší jen vlastník
 * firmy, kolega ani zákazník ne. Poznámka s výslovným `false` se chová jako dřív; bez pole je
 * o penězích (fail-closed jako `remember`, manažer 11. 11. 2026). Odpověď vyřizuje exekutor
 * z logu událostí, proto bez obalující transakce.
 */

uses(CleanDatabase::class);

const NOTE_MONEY = 'Doplatek za koupelnu pošlu až v pondělí.';

const NOTE_PLAIN = 'Zvoňte dvakrát, máme psa.';

/**
 * Firma s vlastníkem, kolegou bez role vlastníka a místností zákazníka.
 *
 * @return array{firm: Company, owner: string, colleague: string, room: string, person: string}
 */
function noteMoneyFirm(): array
{
    $firm = Companies::create('Hájek instalatérství');
    $owner = Proposals::tradesman($firm);
    $colleague = Companies::user();
    Companies::addMember($firm, $colleague, 'member');
    $room = Proposals::room($firm);

    return ['firm' => $firm, 'owner' => $owner, 'colleague' => $colleague->id, 'room' => $room, 'person' => (string) Rooms::room($firm, $room)->person_id];
}

/**
 * Poznámka od zákazníka s polem `$flag`, na kterou člen `$answerer` odpoví „Zapamatovat“ a exekutor
 * odpověď vyřídí; vrátí ID otázky.
 *
 * @param  array<string, mixed>  $flag
 */
function noteMoneyRemembered(Company $firm, string $room, string $text, array $flag, string $answerer): string
{
    $question = Proposals::id(Proposals::raise($firm, 'question', ['kind' => 'customer_note', 'text' => $text, ...$flag], $room));
    Proposals::answer($firm, $answerer, $question, ['option' => 'remember']);
    app(EventConsumers::class)->run();

    return $question;
}

/** @return list<string> */
function noteMoneyHeard(Company $firm, MemoryAudience $audience): array
{
    return CompanyContext::run($firm->id, fn () => HeldMemories::for($audience)->pluck('text')->sort()->values()->all());
}

/**
 * Paměti, jak je dá Šuplík (`$actor` řemeslník) nebo čtecí nástroj (`$actor` Bára za člena).
 *
 * @return list<string>
 */
function noteMoneyListed(Company $firm, Actor $actor): array
{
    return CompanyContext::run($firm->id, function () use ($actor): array {
        $kinds = app(RecordKinds::class);
        $titles = array_map(fn (RecordRow $row) => $row->title, $kinds->list($kinds->query('memories'), $actor)->items);
        sort($titles);

        return $titles;
    });
}

/** @return array<string, bool> text paměti => příznak peněz */
function noteMoneyFlags(Company $firm): array
{
    return CompanyContext::run($firm->id, fn () => DB::table('memories')->whereNull('forgotten_at')->pluck('about_money', 'text')->all());
}

it('potvrzenou poznámku o penězích slyší jen vlastník; kolega, i když ji potvrdil, ani zákazník ne; běžnou slyší jako dřív', function (array $money) {
    ['firm' => $firm, 'owner' => $owner, 'colleague' => $colleague, 'room' => $room, 'person' => $person] = noteMoneyFirm();

    noteMoneyRemembered($firm, $room, NOTE_MONEY, $money, $colleague);
    noteMoneyRemembered($firm, $room, NOTE_PLAIN, ['about_money' => false], $owner);

    expect(noteMoneyFlags($firm))->toBe([NOTE_MONEY => true, NOTE_PLAIN => false])
        // Rozhovor: posluchač paměti člena a zákazníka.
        ->and(noteMoneyHeard($firm, MemoryAudience::member($owner)))->toBe([NOTE_MONEY, NOTE_PLAIN])
        ->and(noteMoneyHeard($firm, MemoryAudience::member($colleague)))->toBe([NOTE_PLAIN])
        ->and(noteMoneyHeard($firm, MemoryAudience::customer($person)))->toBe([NOTE_PLAIN])
        // Šuplík a čtecí nástroje.
        ->and(noteMoneyListed($firm, Actor::tradesman($firm->id, $owner)))->toBe([NOTE_MONEY, NOTE_PLAIN])
        ->and(noteMoneyListed($firm, Actor::assistantFor($firm->id, $owner)))->toBe([NOTE_MONEY, NOTE_PLAIN])
        ->and(noteMoneyListed($firm, Actor::tradesman($firm->id, $colleague)))->toBe([NOTE_PLAIN])
        ->and(noteMoneyListed($firm, Actor::assistantFor($firm->id, $colleague)))->toBe([NOTE_PLAIN])
        ->and(noteMoneyListed($firm, Actor::assistant($firm->id)))->toBe([NOTE_PLAIN]);
})->with([
    'poznámka o penězích' => [['about_money' => true]],
    // Poznámka položená před #989 pole nemá a je fail-closed jako `remember` (manažer 11. 11. 2026).
    'poznámka bez pole' => [[]],
]);

it('příznak peněz je v obsahu otázky i ve vstupu příkazu jen true, nebo false', function (mixed $flag) {
    ['firm' => $firm, 'room' => $room] = noteMoneyFirm();
    $command = app(RememberCustomerNoteCommand::class);

    $raised = Proposals::raise($firm, 'question', ['kind' => 'customer_note', 'text' => NOTE_MONEY, 'about_money' => $flag], $room);

    expect($raised->ok())->toBeFalse()
        ->and(fn () => $command->validate(['text' => NOTE_MONEY, 'about_money' => $flag], new SubjectRef(RoomSubject::NAME, $room)))->toThrow(Rejection::class);
})->with([
    'null' => [null],
    'text "true"' => ['true'],
    'jednička' => [1],
]);

it('vstup příkazu s příznakem true, false, nebo bez něj (poznámka položená před #989) projde', function (array $flag) {
    ['room' => $room] = noteMoneyFirm();

    expect(fn () => app(RememberCustomerNoteCommand::class)->validate(['text' => NOTE_MONEY, ...$flag], new SubjectRef(RoomSubject::NAME, $room)))->not->toThrow(Rejection::class);
})->with([
    'true' => [['about_money' => true]],
    'false' => [['about_money' => false]],
    'bez pole' => [[]],
]);

it('po zapomenutí paměti z poznámky o penězích zmizí slova zákazníka, příznak v otázce zůstane', function () {
    ['firm' => $firm, 'owner' => $owner, 'room' => $room] = noteMoneyFirm();
    $question = noteMoneyRemembered($firm, $room, NOTE_MONEY, ['about_money' => true], $owner);
    $memory = CompanyContext::run($firm->id, fn () => DB::table('memories')->value('id'));

    expect(Memories::forget($firm, $memory)->ok())->toBeTrue()
        ->and(Proposals::load($firm, $question)->payload)->toBe(['kind' => 'customer_note', 'text' => '', 'about_money' => true])
        ->and(Memories::stored($firm, $memory)['text'])->toBeNull();
});
