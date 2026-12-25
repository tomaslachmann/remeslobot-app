<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Internal\TurnRounds;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnFailed;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\Appointments;
use Tests\Support\Assistant\NoteTool;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteNote;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;

/*
 * Nová zpráva během tahu (#844): co řemeslník dopíše, než tah znovu zavolá model, dostane Bára
 * v témže tahu jako další zprávu a odpoví jednou. Režim je skutečný `tradesman`, jen s testovacím
 * zápisovým nástrojem, na kterém je vidět, že se po obnově neprovede podruhé.
 * Tah zapisuje kroky a záznamy volání vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    app()->tag([NoteTool::class], AssistantServiceProvider::TOOLS);
    app()->forgetInstance(TurnTools::class);
    NoteTool::$modes = null;
    WriteNote::$executed = [];
});

afterEach(fn () => Turns::repairInserts());

const LATE_INPUT = 'Myslím jen letos.';

/** Řemeslník dopíše `$text` do svého rozhovoru; vrátí id záznamu. */
function tradesmanAdds(Appointments $scene, string $text): string
{
    $id = (string) Str::uuid7();
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => $text], entryId: $id);

    return $id;
}

/** Odpověď modelu s voláním zápisového nástroje `$id`. */
function noteCall(string $id): Reply
{
    return Reply::withToolCall('write_note', ['text' => $id], id: $id);
}

/** Textové zprávy uživatele v promptu, které nesou `$text`. */
function promptMessagesWith(Prompt $prompt, string $text): int
{
    return count(array_filter($prompt->messages, fn (Message $message) => ($message->content[0] ?? null) instanceof Text && str_contains($message->content[0]->text, $text)));
}

it('zpráva mezi dvěma voláními modelu je v témže tahu jako další zpráva uživatele a odpověď je jedna', function () {
    $scene = Appointments::scene();
    $late = null;
    $model = TradesmanTurns::ask($scene, 'Kdo mi dluží?', [
        function () use ($scene, &$late) {
            $late = tradesmanAdds($scene, LATE_INPUT);

            return noteCall('call_note');
        },
        Reply::withText('Letos ti dluží Novák.'),
    ]);
    [$turn] = Turns::all($scene->company);
    $second = $model->prompts()[1];
    $added = $second->messages[array_key_last($second->messages)];
    $envelope = json_decode($added->content[0]->text, true, flags: JSON_THROW_ON_ERROR);

    expect($model->prompts())->toHaveCount(2)
        ->and(Turns::inputsOf($model->prompts()[0]))->not->toContain(LATE_INPUT)
        ->and($second->messages)->toHaveCount(4)
        ->and($added->role->value)->toBe('user')
        // Týž obal jako vrstva 6 na začátku tahu.
        ->and($envelope)->toHaveCount(1)
        ->and($envelope[0]['body'])->toBe(LATE_INPUT)
        ->and(array_keys($envelope[0]))->toEqualCanonicalizing(array_keys(json_decode(Turns::inputsOf($second), true, flags: JSON_THROW_ON_ERROR)[0]))
        ->and(array_column(TradesmanTurns::entries($scene), 0))->toBe(['text_user', 'text_user', 'text_assistant'])
        ->and(Turns::all($scene->company))->toHaveCount(1)
        ->and($turn)->state->toBe('done')->last_input_id->toBe($late)
        ->and(TradesmanTurns::run($scene))->toBeFalse()
        ->and(Turns::all($scene->company))->toHaveCount(1);
});

it('zpráva dopsaná za běhu tahu má v obalu posun pásma firmy jako vstup na začátku tahu (#663)', function () {
    $this->travelTo('2026-11-09T23:30:00Z');
    $scene = Appointments::scene();
    CompanyActions::run($scene->company, new SetRawTimezone('Asia/Tokyo'));
    $model = TradesmanTurns::ask($scene, 'Kdo mi dluží?', [
        function () use ($scene) {
            $this->travelTo('2026-11-09T23:31:00Z');
            tradesmanAdds($scene, LATE_INPUT);

            return noteCall('call_note');
        },
        Reply::withText('Letos ti dluží Novák.'),
    ]);

    $second = $model->prompts()[1];
    $late = json_decode($second->messages[array_key_last($second->messages)]->content[0]->text, true, flags: JSON_THROW_ON_ERROR);
    expect(json_decode(Turns::inputsOf($second), true, flags: JSON_THROW_ON_ERROR)[0]['received_at'])->toBe('2026-11-10T08:30:00+09:00')
        ->and($late[0])->toMatchArray(['body' => LATE_INPUT, 'received_at' => '2026-11-10T08:31:00+09:00']);
});

it('tah vezme každou zprávu, která přijde před dalším voláním, právě jednou', function () {
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Kdo mi dluží?', [
        function () use ($scene) {
            tradesmanAdds($scene, LATE_INPUT);

            return noteCall('call_first');
        },
        function () use ($scene) {
            tradesmanAdds($scene, 'A pošli mi to ráno.');

            return noteCall('call_second');
        },
        Reply::withText('Letos ti dluží Novák, ráno ti to pošlu.'),
    ]);
    $last = $model->prompts()[2];

    expect(promptMessagesWith($last, LATE_INPUT))->toBe(1)
        ->and(promptMessagesWith($last, 'A pošli mi to ráno.'))->toBe(1)
        ->and(array_column(TradesmanTurns::entries($scene), 0))->toBe(['text_user', 'text_user', 'text_user', 'text_assistant'])
        ->and(Turns::notesWritten($scene->company))->toBe(2);
});

it('zpráva po posledním volání modelu založí nový tah jako dnes', function () {
    $scene = Appointments::scene();
    $late = null;
    $model = TradesmanTurns::ask($scene, 'Kdo mi dluží?', [
        function () use ($scene, &$late) {
            $late = tradesmanAdds($scene, LATE_INPUT);

            return Reply::withText('Dluží ti Novák.');
        },
    ]);

    expect(Turns::all($scene->company)[0])->state->toBe('done')
        ->and(Turns::all($scene->company)[0]->last_input_id)->not->toBe($late);

    $next = FakeModel::swap([Reply::withText('Letos taky Novák.')]);

    expect(TradesmanTurns::run($scene))->toBeFalse()
        ->and($model->prompts())->toHaveCount(1)
        ->and(Turns::inputsOf($next->prompts()[0]))->toContain(LATE_INPUT)->not->toContain('Kdo mi dluží?')
        ->and(Turns::all($scene->company))->toHaveCount(2)
        ->and(Turns::all($scene->company)[1]->last_input_id)->toBe($late);
});

it('tah na pojistce kol model nezavolá a zprávu nechá dalšímu tahu', function () {
    $scene = Appointments::scene();
    $late = null;
    $note = fn (int $i) => new Reply([new ToolCall("call_{$i}", 'write_note', json_encode(['text' => "Poznámka {$i}"], JSON_THROW_ON_ERROR))], StopReason::ToolCall);
    $model = TradesmanTurns::ask($scene, 'Kdo mi dluží?', [
        ...array_map($note, range(1, TurnRounds::LIMIT - 1)),
        // Zpráva přijde v posledním kole: po něm se model už nezavolá, takže ji tah nevezme.
        function () use ($scene, &$late, $note) {
            $late = tradesmanAdds($scene, LATE_INPUT);

            return $note(TurnRounds::LIMIT);
        },
    ]);

    expect($model->prompts())->toHaveCount(TurnRounds::LIMIT)
        ->and(Turns::all($scene->company)[0]->last_input_id)->not->toBe($late);

    $next = FakeModel::swap([Reply::withText('Letos Novák.')]);

    expect(TradesmanTurns::run($scene))->toBeFalse()
        ->and(Turns::inputsOf($next->prompts()[0]))->toContain(LATE_INPUT)
        ->and(Turns::all($scene->company)[1]->last_input_id)->toBe($late);
});

it('pád mezi nástrojem a jeho výsledkem: obnova skládá vstup ze záznamu volání, nevezme ho dvakrát a nástroje neprovede podruhé', function () {
    $scene = Appointments::scene();
    $late = null;
    $replies = [
        function () use ($scene, &$late) {
            $late = tradesmanAdds($scene, LATE_INPUT);

            return noteCall('call_first');
        },
        function () {
            // Druhá odpověď se uloží, její nástroj proběhne, ale výsledek se nezapíše.
            Turns::breakInserts('assistant_turn_steps', 'tool_result');

            return noteCall('call_second');
        },
    ];

    expect(fn () => TradesmanTurns::ask($scene, 'Kdo mi dluží?', $replies))->toThrow(TurnFailed::class);
    [$running] = Turns::all($scene->company);
    expect($running)->state->toBe('running')->last_input_id->toBe($late);

    Turns::repairInserts();
    $resumed = FakeModel::swap([Reply::withText('Letos ti dluží Novák.')]);

    expect(TradesmanTurns::run($scene))->toBeFalse();
    [$turn] = Turns::all($scene->company);

    expect($resumed->prompts())->toHaveCount(1)
        ->and(promptMessagesWith($resumed->prompts()[0], LATE_INPUT))->toBe(1)
        ->and($turn)->state->toBe('done')->last_input_id->toBe($late)
        ->and(WriteNote::$executed)->toBe(['call_first', 'call_second'])
        ->and(Turns::notesWritten($scene->company))->toBe(2)
        ->and(array_column(TradesmanTurns::entries($scene), 0))->toBe(['text_user', 'text_user', 'text_assistant']);
});

it('volání s novým vstupem selže: rozsah tahu se neposune a obnova vstup vezme právě jednou', function () {
    $scene = Appointments::scene();
    $late = null;
    $replies = [
        function () use ($scene, &$late) {
            $late = tradesmanAdds($scene, LATE_INPUT);

            return noteCall('call_first');
        },
        fn () => throw ModelFailed::because('Anthropic nedostupný.'),
    ];

    expect(fn () => TradesmanTurns::ask($scene, 'Kdo mi dluží?', $replies))->toThrow(TurnFailed::class);
    expect(Turns::all($scene->company)[0]->last_input_id)->not->toBe($late);

    $resumed = FakeModel::swap([Reply::withText('Letos ti dluží Novák.')]);
    TradesmanTurns::run($scene);
    [$turn] = Turns::all($scene->company);

    expect(promptMessagesWith($resumed->prompts()[0], LATE_INPUT))->toBe(1)
        ->and($turn)->state->toBe('done')->last_input_id->toBe($late)
        ->and(WriteNote::$executed)->toBe(['call_first'])
        ->and(Turns::all($scene->company))->toHaveCount(1);
});

it('odpověď s novým vstupem se neuloží: krok ani rozsah tahu se nerozejdou a vstup se vezme jednou', function () {
    $scene = Appointments::scene();
    $late = null;
    $replies = [
        function () use ($scene, &$late) {
            $late = tradesmanAdds($scene, LATE_INPUT);

            return noteCall('call_first');
        },
        function () {
            // První odpověď je uložená; spadne až zápis téhle.
            Turns::breakInserts('assistant_turn_steps', 'model_reply');

            return Reply::withText('Tahle odpověď se nezapíše.');
        },
    ];

    expect(fn () => TradesmanTurns::ask($scene, 'Kdo mi dluží?', $replies))->toThrow(TurnFailed::class);
    expect(Turns::all($scene->company)[0]->last_input_id)->not->toBe($late);

    Turns::repairInserts();
    $resumed = FakeModel::swap([Reply::withText('Letos ti dluží Novák.')]);
    TradesmanTurns::run($scene);

    expect(promptMessagesWith($resumed->prompts()[0], LATE_INPUT))->toBe(1)
        ->and(Turns::all($scene->company)[0])->state->toBe('done')->last_input_id->toBe($late)
        ->and(array_column(TradesmanTurns::entries($scene), 0))->toBe(['text_user', 'text_user', 'text_assistant']);
});

it('rozsah tahu, který za běhu přerostl dávku vstupů, se čte celý i s nejnovější zprávou', function () {
    $scene = Appointments::scene();
    foreach (range(1, 19) as $i) {
        Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => "Zpráva {$i}."]);
    }
    $late = null;
    // Dvacátá zpráva zaplní dávku tahu, jednadvacátá přijde za běhu.
    $model = TradesmanTurns::ask($scene, 'Kdo mi dluží?', [
        function () use ($scene, &$late) {
            $late = tradesmanAdds($scene, LATE_INPUT);

            return noteCall('call_note');
        },
        Reply::withText('Letos ti dluží Novák.'),
    ]);
    [$turn] = Turns::all($scene->company);
    $range = CompanyContext::run($scene->company->id, fn () => app(ConversationTurnSubject::class)
        ->inputs($scene->workerId, [], $turn->after_input_id, $turn->last_input_id, resume: true));

    expect(json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR))->toHaveCount(20)
        ->and($turn)->state->toBe('done')->last_input_id->toBe($late)
        ->and($range->items)->toHaveCount(21)
        ->and($range->last()->id)->toBe($late)
        ->and(TradesmanTurns::run($scene))->toBeFalse()
        ->and(Turns::all($scene->company))->toHaveCount(1);
});

it('tah vezme nejvýš dávku nejstarších zpráv a zbytek nechá dalšímu tahu', function () {
    $scene = Appointments::scene();
    $ids = array_map(fn (int $i) => tradesmanAdds($scene, "Zpráva číslo {$i}."), range(1, 21));
    $model = FakeModel::swap([Reply::withText('Beru to popořadě.')]);

    expect(TradesmanTurns::run($scene))->toBeTrue()
        ->and(json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR))->toHaveCount(20)
        ->and(Turns::all($scene->company)[0]->last_input_id)->toBe($ids[19]);

    $next = FakeModel::swap([Reply::withText('A tohle taky.')]);

    expect(TradesmanTurns::run($scene))->toBeFalse()
        ->and(array_column(json_decode(Turns::inputsOf($next->prompts()[0]), true, flags: JSON_THROW_ON_ERROR), 'body'))->toBe(['Zpráva číslo 21.'])
        ->and(Turns::all($scene->company)[1])->after_input_id->toBe($ids[19])->last_input_id->toBe($ids[20]);
});

it('za běhu tah dobere nejvýš dávku nejstarších zpráv a zbytek nechá dalšímu tahu', function () {
    $scene = Appointments::scene();
    $ids = [];
    $model = TradesmanTurns::ask($scene, 'Kdo mi dluží?', [
        function () use ($scene, &$ids) {
            $ids = array_map(fn (int $i) => tradesmanAdds($scene, "Zpráva číslo {$i}."), range(1, 21));

            return noteCall('call_note');
        },
        Reply::withText('Dluží ti Novák.'),
    ]);
    $second = $model->prompts()[1];
    $added = json_decode($second->messages[array_key_last($second->messages)]->content[0]->text, true, flags: JSON_THROW_ON_ERROR);

    expect($added)->toHaveCount(20)
        ->and($added[19]['body'])->toBe('Zpráva číslo 20.')
        ->and(Turns::all($scene->company)[0])->state->toBe('done')->last_input_id->toBe($ids[19]);

    $next = FakeModel::swap([Reply::withText('A tohle taky.')]);

    expect(TradesmanTurns::run($scene))->toBeFalse()
        ->and(array_column(json_decode(Turns::inputsOf($next->prompts()[0]), true, flags: JSON_THROW_ON_ERROR), 'body'))->toBe(['Zpráva číslo 21.'])
        ->and(Turns::all($scene->company)[1]->last_input_id)->toBe($ids[20]);
});

it('pomalejší worker rozsah tahu nevrátí za to, co mezitím vzal jiný', function () {
    $scene = Appointments::scene();
    $late = null;
    $later = null;
    TradesmanTurns::ask($scene, 'Kdo mi dluží?', [
        function () use ($scene, &$late) {
            $late = tradesmanAdds($scene, LATE_INPUT);

            return noteCall('call_note');
        },
        function () use ($scene, &$later) {
            // Zatímco tohle volání běží, tah převzal jiný worker a vzal i další zprávu.
            $later = tradesmanAdds($scene, 'A pošli mi to ráno.');
            DB::connection(Connections::OWNER)->update('update assistant_turns set last_input_id = ?', [$later]);

            return Reply::withText('Letos ti dluží Novák.');
        },
    ]);

    expect($later)->not->toBe($late)
        ->and(Turns::all($scene->company)[0])->state->toBe('done')->last_input_id->toBe($later);
});

it('rychlejší worker rozsah tahu posune dál, i když ho mezitím posunul pomalejší na dřívější zprávu', function () {
    $scene = Appointments::scene();
    $first = null;
    $second = null;
    TradesmanTurns::ask($scene, 'Kdo mi dluží?', [
        function () use ($scene, &$first, &$second) {
            $first = tradesmanAdds($scene, LATE_INPUT);
            $second = tradesmanAdds($scene, 'A pošli mi to ráno.');

            return noteCall('call_note');
        },
        function () use (&$first) {
            // Volání nese obě zprávy; pomalejší worker, který stihl přečíst jen první, mezitím zapsal svůj posun.
            DB::connection(Connections::OWNER)->update('update assistant_turns set last_input_id = ?', [$first]);

            return Reply::withText('Letos ti dluží Novák, ráno ti to pošlu.');
        },
    ]);

    expect(Turns::all($scene->company)[0])->state->toBe('done')->last_input_id->toBe($second);
});
