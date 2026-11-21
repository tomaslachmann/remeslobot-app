<?php

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Jak řemeslník vyřídil karty subjektu (#1178): složka nese vyřízené karty za poslední 2 týdny se zněním,
 * odpovědí a výsledkem, čekající zůstávají jen v otevřených věcech. Exekutor je konzument, který vidí jen
 * commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Proposals::registerTestModules());

function settledCardsDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** Otázka s vlastním zněním (stejná čekající by druhá nevznikla); vrátí ID návrhu. */
function settledCardsQuestion(Appointments $scene, string $room, string $text): string
{
    return Proposals::id(Proposals::raise($scene->company, 'question', ['kind' => 'text', 'text' => $text, 'options' => ['zítra', 'v pátek']], $room));
}

it('vyřízená karta nese znění, odpověď a výsledek; čekající mezi vyřízenými není', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $answered = settledCardsQuestion($a, $room, 'Kdy můžeš k Novákům?');
    $declined = Proposals::approval($a->company, $room);
    $pending = settledCardsQuestion($a, $room, 'Bereš i podlahu v kuchyni?');
    settledCardsDrain();
    Proposals::answer($a->company, $a->workerId, $answered, ['option' => 'v pátek']);
    Proposals::answer($a->company, $a->workerId, $declined, ['decision' => 'decline']);
    settledCardsDrain();

    $dossier = Dossiers::of($a->company, CueSubject::ROOM, $room);
    $cards = array_column($dossier['settled_cards'], null, 'id');

    expect(array_keys($cards))->toEqualCanonicalizing([$answered, $declined])
        ->and($cards[$answered])->toMatchArray(['type' => 'question', 'text' => 'Kdy můžeš k Novákům?', 'answer' => 'v pátek', 'result' => 'answered'])
        ->and($cards[$answered]['settled_at'])->toBeString()
        ->and($cards[$declined])->toMatchArray(['type' => 'approval', 'text' => 'Poslat Novákovi odpověď?', 'result' => 'declined'])
        ->and(array_column($dossier['open_items']['waiting_for_tradesman'], 'id'))->toBe([$pending]);
});

it('bere jen poslední 2 týdny a jen karty subjektu', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $other = Proposals::room($a->company, '+420602999888');
    $old = settledCardsQuestion($a, $room, 'Kdy můžeš k Novákům?');
    $recent = settledCardsQuestion($a, $room, 'Bereš i podlahu v kuchyni?');
    $elsewhere = settledCardsQuestion($a, $other, 'Kdy můžeš k Svobodům?');
    settledCardsDrain();
    foreach ([$old, $recent, $elsewhere] as $card) {
        Proposals::answer($a->company, $a->workerId, $card, ['option' => 'zítra']);
    }
    settledCardsDrain();
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $old)->update(['settled_at' => CarbonImmutable::now()->subDays(Dossier::DAYS + 1)]);

    expect(array_column(Dossiers::of($a->company, CueSubject::ROOM, $room)['settled_cards'], 'id'))->toBe([$recent]);
});

it('cizí firma vyřízené karty jiné firmy ve složce nevidí', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $card = settledCardsQuestion($a, $room, 'Kdy můžeš k Novákům?');
    settledCardsDrain();
    Proposals::answer($a->company, $a->workerId, $card, ['option' => 'zítra']);
    settledCardsDrain();
    $b = Appointments::scene(Companies::create('Novák střechy'), '602333444');

    expect(Dossiers::of($b->company, CueSubject::ROOM, Dossiers::room($b->company, $b->customerId))['settled_cards'])->toBe([])
        ->and(Dossiers::text($b->company, CueSubject::JOB, $b->jobId))->not->toContain($card);
});
