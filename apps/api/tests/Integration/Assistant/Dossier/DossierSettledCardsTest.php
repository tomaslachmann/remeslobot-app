<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\DossierSettledCards;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Jak řemeslník vyřídil karty subjektu (#1178, rozhodnutí orchestrátora 21. 11. 2026 při review #1258):
 *
 * | Situace | Ve složce (`settled_cards`) |
 * |---|---|
 * | zodpovězená otázka, zamítnuté schválení | znění, odpověď a výsledek; čekající karta jen v otevřených věcech |
 * | schválení zamítnuté větou v rozhovoru / ťuknutím | co k němu řekl, v `said` / `said` chybí |
 * | potvrzené oznámení (bez odpovědi slovy) | znění a výsledek, prázdné pole klíčem chybí |
 * | schválení, které do místnosti dalo zprávu | chybí (je ve zprávách) |
 * | karta stažená Bárou / zrušená řemeslníkem | chybí / je tam |
 * | odpověď kolegy na kartu z cizího rozhovoru | odpověď je tam (složka je pohled firmy) |
 * | 12 vyřízených karet | 10 nejnovějších, od nejstarší |
 * | starší otázka pod 10 novějšími kartami staženými Bárou | otázka je tam (limit až po filtru) |
 * | dlouhé znění a odpověď | zkrácené jako zprávy, s příznakem |
 * | vyřízená před víc než 2 týdny, jiný subjekt | chybí |
 * | karta z anonymní místnosti přiřazené člověku | je tam (spojená místa) |
 *
 * Izolace firem je v `DossierBoundaryTest`. Exekutor je konzument, který vidí jen commitnuté události, proto čistá
 * databáze. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Proposals::registerTestModules();
    Outbound::registerTestModules();
    // Tahy, které vyřízení karet spustí (podnět, navazující tah), tu neběží: test čte jen složku.
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->room = Dossiers::room($this->scene->company, $this->scene->customerId);
});

/** Otázka s vlastním zněním (stejná čekající by druhá nevznikla); vrátí ID návrhu. */
function settledCardsQuestion(Appointments $scene, string $room, string $text, ?string $turnId = null): string
{
    return Proposals::id(Proposals::send($scene->company, Proposals::make('question', ['kind' => 'text', 'text' => $text, 'options' => ['zítra', 'v pátek']], $room, turnId: $turnId)));
}

/** @return array<string, array<string, mixed>> vyřízené karty ve složce místnosti podle ID */
function settledCardsOf(Appointments $scene, string $room): array
{
    return array_column(Dossiers::of($scene->company, CueSubject::ROOM, $room)['settled_cards'], null, 'id');
}

it('zodpovězená otázka a zamítnuté schválení nesou znění, odpověď a výsledek; čekající karta mezi vyřízenými není', function () {
    $answered = settledCardsQuestion($this->scene, $this->room, 'Kdy můžeš k Novákům?');
    $declined = Proposals::approval($this->scene->company, $this->room);
    $pending = settledCardsQuestion($this->scene, $this->room, 'Bereš i podlahu v kuchyni?');
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $answered, ['option' => 'v pátek']);
    Proposals::answer($this->scene->company, $this->scene->workerId, $declined, ['decision' => 'decline']);
    Turns::drainEvents();

    $dossier = Dossiers::of($this->scene->company, CueSubject::ROOM, $this->room);
    $cards = array_column($dossier['settled_cards'], null, 'id');

    expect(array_keys($cards))->toEqualCanonicalizing([$answered, $declined])
        ->and(array_keys($cards[$answered]))->toEqualCanonicalizing(['id', 'type', 'settled_at', 'text', 'answer', 'answered', 'result'])
        // Kdy řemeslník odpověděl, ve stejném tvaru jako podklad kontroly (#1281 A3): podle něj model převede „zítra“ na den.
        ->and(array_keys($cards[$answered]['answered']))->toEqualCanonicalizing(['date', 'weekday', 'time'])
        ->and($cards[$declined])->not->toHaveKey('answered')
        ->and($cards[$answered])->toMatchArray(['type' => 'question', 'text' => 'Kdy můžeš k Novákům?', 'answer' => 'v pátek', 'result' => 'answered'])
        ->and($cards[$declined])->toMatchArray(['type' => 'approval', 'text' => 'Poslat Novákovi odpověď?', 'result' => 'declined'])
        ->and(array_column($dossier['open_items']['waiting_for_tradesman'], 'id'))->toBe([$pending]);
});

it('schválení zamítnuté větou nese, co k němu řemeslník řekl; ťuknutí slova nemá (#1819)', function () {
    $said = 'Ne, nic jí nepiš, zavolám jí.';
    $bySentence = Proposals::approval($this->scene->company, $this->room);
    $tapped = Proposals::approval($this->scene->company, $this->room, text: 'Poslat Novákovi ještě jednu odpověď?');
    Turns::drainEvents();
    $sentence = new AnswerCardBySentence($bySentence, ['decision' => 'decline'], $said, $said, awaitedInTurn: true);
    expect(app(Actions::class)->run(Actor::assistantFor($this->scene->company->id, $this->scene->workerId), $sentence, (string) Str::uuid7())->ok())->toBeTrue();
    Proposals::answer($this->scene->company, $this->scene->workerId, $tapped, ['decision' => 'decline']);
    Turns::drainEvents();
    $cards = settledCardsOf($this->scene, $this->room);

    expect($cards[$bySentence] ?? null)->toMatchArray(['result' => 'declined', 'said' => $said])
        ->and($cards[$tapped] ?? null)->toMatchArray(['result' => 'declined'])->not->toHaveKey('said');
});

it('potvrzené oznámení nemá odpověď slovy: prázdné pole ve složce klíčem chybí, ne jako null (review #1258 kolo 2 L2)', function () {
    $card = Proposals::id(Proposals::send($this->scene->company, Proposals::make('notice', ['text' => 'Novák poslal fotky koupelny.'], $this->room)));
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['acknowledged' => true]);
    Turns::drainEvents();

    $shown = settledCardsOf($this->scene, $this->room)[$card] ?? [];

    expect(array_keys($shown))->toEqualCanonicalizing(['id', 'type', 'settled_at', 'text', 'result'])
        ->and($shown)->toMatchArray(['type' => 'notice', 'text' => 'Novák poslal fotky koupelny.', 'result' => 'answered']);
});

it('schválení, které do místnosti dalo zprávu, ve vyřízených kartách není: zpráva je ve složce mezi zprávami', function () {
    $card = Proposals::approval($this->scene->company, $this->room);
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'approve']);
    Turns::drainEvents();
    expect(settledCardsOf($this->scene, $this->room))->toHaveKey($card);
    // Zpráva karty: odchozí zpráva místnosti s odkazem na návrh, jak ji zakládá příkaz odpovědi zákazníkovi.
    $message = Outbound::queued($this->scene->company, Outbound::send($this->scene->company, $this->room, new ReminderTemplate, InitiatedBy::Assistant));
    Dossiers::patchMessage($message->id, ['proposal_id' => $card]);

    expect(CompanyContext::run($this->scene->company->id, fn () => app(ApprovedMessages::class)->ofProposals([$card])))->toHaveKey($card)
        ->and(settledCardsOf($this->scene, $this->room))->toBe([]);
});

it('kartu staženou Bárou řemeslník nerozhodl, takže chybí; zrušenou řemeslníkem složka nese', function () {
    $byAssistant = settledCardsQuestion($this->scene, $this->room, 'Kdy můžeš k Novákům?');
    Turns::drainEvents();
    expect(app(DomainProposals::class)->withdraw(Actor::assistant($this->scene->company->id), $byAssistant, (string) Str::uuid7())->ok())->toBeTrue();
    $byTradesman = Proposals::cancelledByTradesman($this->scene->company, $this->room);
    Turns::drainEvents();

    expect(array_keys(settledCardsOf($this->scene, $this->room)))->toBe([$byTradesman])
        ->and(settledCardsOf($this->scene, $this->room)[$byTradesman]['result'])->toBe('withdrawn');
});

it('odpověď kolegy na kartu z cizího rozhovoru složka nese: je to pohled firmy, ne vlastníka rozhovoru (review #1258 L4)', function () {
    $owner = Proposals::tradesman($this->scene->company);
    $card = settledCardsQuestion($this->scene, $this->room, 'Kdy můžeš k Novákům?', Turns::finished($this->scene->company, AssistantMode::Tradesman, $owner, 'conversation'));
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['option' => 'zítra']);
    Turns::drainEvents();

    expect(settledCardsOf($this->scene, $this->room)[$card] ?? null)->toMatchArray(['answer' => 'zítra', 'result' => 'answered']);
});

it('nese nejvýš 10 nejnovějších vyřízených karet, od nejstarší', function () {
    $cards = [];
    foreach (range(1, DossierSettledCards::LIMIT + 2) as $i) {
        $cards[$i] = settledCardsQuestion($this->scene, $this->room, "Otázka číslo {$i}?");
    }
    Turns::drainEvents();
    foreach ($cards as $card) {
        Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['option' => 'zítra']);
    }
    Turns::drainEvents();
    // Vyřízení v zamíchaném pořadí: řadí se podle času vyřízení, ne podle vzniku ani ID.
    foreach ([3, 1, 12, 5, 2, 7, 4, 11, 6, 9, 8, 10] as $minutes => $i) {
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $cards[$i])->update(['settled_at' => CarbonImmutable::now()->subHours(2)->addMinutes($minutes)]);
    }

    expect(array_keys(settledCardsOf($this->scene, $this->room)))->toBe(array_map(fn (int $i) => $cards[$i], [12, 5, 2, 7, 4, 11, 6, 9, 8, 10]));
});

it('limit platí až po vyřazení: starší odpověď pod 10 novějšími kartami staženými Bárou ve složce zůstane (review #1258 kolo 2 L1)', function () {
    $answered = settledCardsQuestion($this->scene, $this->room, 'Kdy můžeš k Novákům?');
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $answered, ['option' => 'v pátek']);
    Turns::drainEvents();
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $answered)->update(['settled_at' => CarbonImmutable::now()->subHour()]);
    foreach (range(1, DossierSettledCards::LIMIT) as $i) {
        $withdrawn = settledCardsQuestion($this->scene, $this->room, "Stažená otázka číslo {$i}?");
        Turns::drainEvents();
        expect(app(DomainProposals::class)->withdraw(Actor::assistant($this->scene->company->id), $withdrawn, (string) Str::uuid7())->ok())->toBeTrue();
    }
    Turns::drainEvents();

    expect(array_keys(settledCardsOf($this->scene, $this->room)))->toBe([$answered]);
});

it('dlouhé znění i odpověď zkrátí jako zprávy složky a řekne to příznakem', function () {
    $long = str_repeat('Dlouhá věta řemeslníka o podlaze. ', 10);
    $card = settledCardsQuestion($this->scene, $this->room, $long);
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['text' => $long]);
    Turns::drainEvents();

    $shown = settledCardsOf($this->scene, $this->room)[$card];

    expect(mb_strlen($shown['text']))->toBe(Dossier::BODY_LENGTH)
        ->and(mb_strlen($shown['answer']))->toBe(Dossier::BODY_LENGTH)
        ->and($shown)->toMatchArray(['text_truncated' => true, 'answer_truncated' => true])
        // Vlastní slova už nese odpověď, podruhé tu nejsou.
        ->not->toHaveKey('said');
});

it('bere jen poslední 2 týdny a jen karty subjektu', function () {
    $other = Proposals::room($this->scene->company, '+420602999888');
    $old = settledCardsQuestion($this->scene, $this->room, 'Kdy můžeš k Novákům?');
    $recent = settledCardsQuestion($this->scene, $this->room, 'Bereš i podlahu v kuchyni?');
    $elsewhere = settledCardsQuestion($this->scene, $other, 'Kdy můžeš k Svobodům?');
    Turns::drainEvents();
    foreach ([$old, $recent, $elsewhere] as $card) {
        Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['option' => 'zítra']);
    }
    Turns::drainEvents();
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $old)->update(['settled_at' => CarbonImmutable::now()->subDays(Dossier::DAYS + 1)]);

    expect(array_keys(settledCardsOf($this->scene, $this->room)))->toBe([$recent]);
});

it('po přiřazení anonymní místnosti člověku nese i karty vyřízené v ní (spojená místa)', function () {
    $company = $this->scene->company;
    $jana = People::create($company, 'Jana', '+420731000111');
    $janaRoom = (string) Rooms::sms($company, '+420731000111', 'Zpráva Jany.')->roomId;
    $anonymous = (string) Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'Dotaz z neznámého čísla.', conversationKey: 'petr'))->roomId;
    $card = settledCardsQuestion($this->scene, $anonymous, 'Kdy můžeš k neznámému?');
    Turns::drainEvents();
    Proposals::answer($company, $this->scene->workerId, $card, ['option' => 'zítra']);
    Turns::drainEvents();
    expect(settledCardsOf($this->scene, $janaRoom))->toBe([]);

    expect(CompanyActions::run($company, new AssignRoom($anonymous, $jana))->ok())->toBeTrue();

    expect(array_keys(settledCardsOf($this->scene, $janaRoom)))->toBe([$card]);
});
