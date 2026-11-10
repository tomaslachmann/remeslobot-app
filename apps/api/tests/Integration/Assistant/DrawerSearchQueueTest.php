<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Drawer\Searches\DrawerSearchState;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Rooms;

/*
 * Fronta hledání ze Šuplíku (#896): které otázky řemeslníka tah vezme a v jakém pořadí. Každá má
 * vlastní tah a odpověď; zrušenou tah přeskočí, hotových se Bára znovu neptá a otázka, kterou
 * tahy přešly bez zápisu, nezůstane viset. Smazaný řádek hledání frontu nezastaví.
 */

uses(CleanDatabase::class);

it('každá otázka má vlastní tah a odpověď, v pořadí, jak je řemeslník položil; otázka z celého šuplíku přihrádku nemá', function () {
    ['scene' => $scene] = RecordTools::scene();
    $first = DrawerSearches::ask($scene, 'Kde je ta faktura za bazén?', section: null);
    $second = DrawerSearches::ask($scene, 'A za saunu?', section: null);

    $model = FakeModel::swap([Reply::withText('V šuplíku nic takového není.'), Reply::withText('Ani tu tam nemáš.')]);
    $pending = [DrawerSearches::runTurn($scene), DrawerSearches::runTurn($scene)];

    expect($pending)->toBe([true, false])
        ->and(DrawerSearches::of($scene, $first)->answer)->toEqual(['sentence' => 'V šuplíku nic takového není.', 'records' => []])
        ->and(DrawerSearches::of($scene, $first)->status_text)->toBeNull()
        ->and(DrawerSearches::of($scene, $second)->answer['sentence'])->toBe('Ani tu tam nemáš.')
        ->and(Turns::inputsOf($model->prompts()[0]))->toContain('bazén')->not->toContain('saunu')
        ->and($model->prompts()[0]->system)->not->toContain('"section"');
});

it('zrušenou otázku tah přeskočí a vezme tu další', function () {
    ['scene' => $scene] = RecordTools::scene();
    $cancelled = DrawerSearches::ask($scene, 'Kde je ta faktura za bazén?');
    $next = DrawerSearches::ask($scene, 'Kdy jsem byl u Nováka?', section: 'days');
    DrawerSearches::cancel($cancelled);
    $model = FakeModel::swap([Reply::withText('Naposledy v září.')]);

    $pending = DrawerSearches::runTurn($scene);

    expect($pending)->toBeFalse()
        ->and(array_column(Turns::all($scene->company), 'last_input_id'))->toBe([$next])
        ->and(Turns::inputsOf($model->prompts()[0]))->toContain('Nováka')->not->toContain('bazén')
        // Bára ví, ve které přihrádce řemeslník je a co do ní patří.
        ->and($model->prompts()[0]->system)->toMatch('/"section": "days",\s+"section_kinds": \[\s+"visits"\s+\]/')
        ->and(DrawerSearches::of($scene, $next)->answer['sentence'])->toBe('Naposledy v září.')
        ->and([DrawerSearches::of($scene, $cancelled)->state, DrawerSearches::of($scene, $cancelled)->answer])->toBe([DrawerSearchState::Searching, null]);
});

it('otázka, která na tah teprve čeká ve frontě, při čtení dál hledá', function () {
    ['scene' => $scene] = RecordTools::scene();
    $first = DrawerSearches::ask($scene, 'Kde je ta faktura za bazén?');
    $queued = DrawerSearches::ask($scene, 'Kdy jsem byl u Nováka?');
    FakeModel::swap([Reply::withText('V šuplíku nic takového není.')]);

    $pending = DrawerSearches::runTurn($scene);
    $read = DrawerSearches::read($scene, $queued);

    expect($pending)->toBeTrue()
        ->and(DrawerSearches::of($scene, $first)->state)->toBe(DrawerSearchState::Done)
        ->and([$read->state, $read->answer])->toBe([DrawerSearchState::Searching, null]);
});

it('otázku, kterou tahy už přešly bez zápisu, čtení dorovná větou zálohy, i když Bára mezitím odpověděla na další', function () {
    ['scene' => $scene] = RecordTools::scene();
    $stuck = DrawerSearches::ask($scene, 'Kde je ta faktura za bazén?');
    FakeModel::swap([fn () => throw new RuntimeException('model spadl')]);
    expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    app(AssistantTurns::class)->lastResort($scene->company->id, DrawerSearchTurnSubject::NAME, $scene->workerId, AssistantMode::DrawerSearch, Turns::all($scene->company)[0]->id, 1, FallbackReason::RetriesExhausted);
    $later = DrawerSearches::ask($scene, 'Kdy jsem byl u Nováka?');
    FakeModel::swap([Reply::withText('Naposledy v září.')]);
    DrawerSearches::runTurn($scene);

    $read = DrawerSearches::read($scene, $stuck);
    $written = Rooms::invocations($scene->company);
    $answered = DrawerSearches::read($scene, $later);

    expect([$read->state, $read->answer])->toEqual([DrawerSearchState::Failed, ['sentence' => DrawerSearches::FALLBACK, 'records' => []]])
        ->and($answered->answer['sentence'])->toBe('Naposledy v září.')
        // Čtení hotového hledání nic nezapisuje.
        ->and(Rooms::invocations($scene->company))->toBe($written);
});

it('smazané hledání, na kterém stojí kurzor tahů, další otázky nezastaví: tah vezme novou a hotových se Bára znovu neptá', function () {
    ['scene' => $scene] = RecordTools::scene();
    $done = DrawerSearches::ask($scene, 'Kde je ta faktura za bazén?');
    $gone = DrawerSearches::ask($scene, 'A za saunu?');
    $model = FakeModel::swap([Reply::withText('V šuplíku nic takového není.'), Reply::withText('Ani tu tam nemáš.'), Reply::withText('Naposledy v září.')]);
    DrawerSearches::runTurn($scene);
    DrawerSearches::runTurn($scene);

    DrawerSearches::delete($gone);
    $new = DrawerSearches::ask($scene, 'Kdy jsem byl u Nováka?');
    // Tah ji teprve vezme: čtení ji do té doby nechá hledat.
    $waiting = DrawerSearches::read($scene, $new);
    $pending = DrawerSearches::runTurn($scene);

    expect($waiting->state)->toBe(DrawerSearchState::Searching)
        ->and($pending)->toBeFalse()
        ->and($model->prompts())->toHaveCount(3)
        ->and(Turns::inputsOf($model->prompts()[2]))->toContain('Nováka')->not->toContain('bazén')
        ->and(DrawerSearches::of($scene, $new)->answer['sentence'])->toBe('Naposledy v září.')
        ->and(DrawerSearches::of($scene, $done)->answer['sentence'])->toBe('V šuplíku nic takového není.');
});

it('obnovený tah čte právě svou otázku, i když se do jeho rozsahu dostala starší nezodpovězená', function () {
    ['scene' => $scene] = RecordTools::scene();
    $own = DrawerSearches::ask($scene, 'Kdy jsem byl u Nováka?');
    FakeModel::swap([fn () => throw new RuntimeException('model spadl')]);
    expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    // Otázka s dřívějším časem, která se zapsala až po založení tahu.
    $older = DrawerSearches::ask($scene, 'Kde je ta faktura za bazén?');
    DB::connection(Connections::OWNER)->update("update drawer_searches set created_at = (select created_at from drawer_searches where id = ?) - interval '1 minute' where id = ?", [$own, $older]);
    $model = FakeModel::swap([Reply::withText('Naposledy v září.')]);

    DrawerSearches::runTurn($scene);

    expect(Turns::all($scene->company))->toHaveCount(1)
        ->and(Turns::inputsOf($model->prompts()[0]))->toContain('Nováka')->not->toContain('bazén')
        ->and(DrawerSearches::of($scene, $own)->answer['sentence'])->toBe('Naposledy v září.')
        ->and(DrawerSearches::of($scene, $older)->answer)->toBeNull();
});

it('otázka položená, zatímco Bára hledá, se k běžícímu tahu nepřidá: dostane vlastní tah a odpověď', function () {
    ['scene' => $scene] = RecordTools::scene();
    $first = DrawerSearches::ask($scene, 'Který Novák měl ten kotel?');
    $second = null;
    $model = FakeModel::swap([
        function () use ($scene, &$second): Reply {
            $second = DrawerSearches::ask($scene, 'Kde je ta faktura za bazén?');

            return Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák'], id: 'call_search');
        },
        Reply::withText('Nováky máš tři.'),
        Reply::withText('V šuplíku nic takového není.'),
    ]);

    $pending = [DrawerSearches::runTurn($scene), DrawerSearches::runTurn($scene)];

    expect($pending)->toBe([true, false])
        ->and(Turns::inputsOf($model->prompts()[1]))->not->toContain('bazén')
        ->and(array_column(Turns::all($scene->company), 'last_input_id'))->toBe([$first, $second])
        ->and(DrawerSearches::of($scene, $first)->answer['sentence'])->toBe('Nováky máš tři.')
        ->and(DrawerSearches::of($scene, $second)->answer['sentence'])->toBe('V šuplíku nic takového není.');
});

it('hledání smazané pod běžícím tahem: obnovený tah skončí bez volání modelu a bez předání, další otázku tah vezme', function () {
    ['scene' => $scene] = RecordTools::scene();
    $gone = DrawerSearches::ask($scene, 'Kdy jsem byl u Nováka?');
    FakeModel::swap([fn () => throw new RuntimeException('model spadl')]);
    expect(fn () => DrawerSearches::runTurn($scene))->toThrow(TurnFailed::class);
    DrawerSearches::delete($gone);
    $next = DrawerSearches::ask($scene, 'Kde je ta faktura za bazén?');
    $model = FakeModel::swap([Reply::withText('V šuplíku nic takového není.')]);

    $pending = [DrawerSearches::runTurn($scene), DrawerSearches::runTurn($scene)];

    expect($pending)->toBe([true, false])
        ->and(array_map(fn ($turn) => [$turn->state, $turn->last_input_id], Turns::all($scene->company)))->toBe([['failed', $gone], ['done', $next]])
        ->and($model->prompts())->toHaveCount(1)
        ->and(DrawerSearches::of($scene, $next)->answer['sentence'])->toBe('V šuplíku nic takového není.')
        ->and(Turns::handoffs($scene->company))->toBe([]);
});
