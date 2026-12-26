<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Company;
use App\Domain\Dictation\Actions\AnswerQuestion;
use App\Domain\Dictation\Actions\AppendSegments;
use App\Domain\Dictation\Actions\FinishDictation;
use App\Domain\Dictation\Actions\RecordWindow;
use App\Domain\Dictation\Actions\StartDictation;
use App\Domain\Dictation\Windows\WindowOutcome;
use App\Domain\People\Actions\ErasePerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;

/*
 * Šev 1 (#1570, díl „diktát“): redakce vstupů příkazů diktátu přes `ErasePerson`.
 *
 * | Vstup příkazu | Po výmazu člověka |
 * |---|---|
 * | segmenty, blok, opravy, otázky, zbytek a odpověď diktátu, který nese ID vymazaného nebo sloučeného, i neprovedené | pole `null` |
 * | ID, pořadí okna, výsledek okna, počty | beze změny |
 * | diktát s ID jen v nabídce otázky nebo v otevřené opravě | pole `null` |
 * | diktát jiného člověka, diktát bez ID člověka, jiná firma | beze změny |
 * | uložený diktát (`dictations`) | beze změny |
 */

const DICTATION_COMMANDS = [AppendSegments::class, RecordWindow::class, FinishDictation::class, AnswerQuestion::class];

/** @return array<string, array{type: string, input: array<string, mixed>, outcome: string, result: mixed, reason: mixed}> */
function dictationInvocations(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->whereIn('command_type', DICTATION_COMMANDS)->orderBy('id')->get()
        ->mapWithKeys(fn (object $row) => [$row->id => [
            'type' => $row->command_type, 'input' => json_decode($row->input, true), 'outcome' => $row->outcome, 'result' => $row->result, 'reason' => $row->reason,
        ]])->all());
}

/** Hodnota slotu „komu“: člověk firmy, bez `$person` jen řečené jméno. */
function saidPerson(?string $person, string $name): array
{
    return $person === null ? ['kind' => 'new_person', 'said' => $name] : ['kind' => 'person', 'person_id' => $person, 'said' => $name];
}

/**
 * Celý diktát se jménem `$name`: segmenty, okno, konec, neprovedená odpověď a segmenty po konci. Hodnotu „komu“ nese
 * blok (`block`), nabídka otázky (`questions`) nebo oprava (`corrections`).
 */
function dictated(Company $company, array $who, string $name, string $where = 'block'): string
{
    $run = fn (Action $action) => CompanyActions::run($company, $action, actor: Actor::tradesman($company->id, (string) Str::uuid7()));
    $ok = function (Action $action) use ($run): array {
        $result = $run($action);
        expect($result->ok())->toBeTrue($action::class.': '.($result->reason ?? ''));

        return $result->data;
    };
    $id = (string) $ok(new StartDictation((string) Str::uuid7()))['dictation_id'];
    $segment = fn (string $key, string $text): array => [['segment_id' => $key, 'text' => $text, 'start_ms' => 0, 'end_ms' => 900]];
    $slot = ['slot' => 'who', 'state' => 'locked', 'value' => $where === 'block' ? $who : saidPerson(null, $name), 'question' => null, 'previous_value' => null, 'frozen_after' => null];
    $block = ['sentence_kind' => 'appointment', 'rows' => [], 'slots' => [$slot]];
    $corrections = $where === 'corrections' ? [['slots' => ['who', 'about'], 'segment_id' => 's1', 'from' => 0, 'to' => 3, 'quote' => $name, 'options' => [['slot' => 'who', 'value' => $who, 'cleared' => false]]]] : [];
    $questions = [['slots' => ['who'], 'question' => "Kterého {$name}?", 'options' => $where === 'questions' ? [$who] : [], 'correction' => null]];
    $ok(new AppendSegments($id, 1, $segment('s1', "zaměření u {$name}")));
    $ok(new RecordWindow($id, (string) Str::uuid7(), 1, 0, true, WindowOutcome::Processed, $block, $corrections, 1, (string) Str::uuid7(), "pozdrav {$name}"));
    $ok(new FinishDictation($id, 1, 1, $block, $corrections, $questions, "pozdrav {$name}"));
    expect($run(new AnswerQuestion($id, ['about'], ['segment_id' => 's1', 'from' => 0, 'to' => 3], 'who', saidPerson(null, $name)))->outcome)->toBe(Outcome::Rejected)
        ->and($run(new AppendSegments($id, 2, $segment('s2', "ještě {$name}")))->outcome)->toBe(Outcome::Rejected);

    return $id;
}

it('text diktátu, který nese ID vymazaného nebo sloučeného, zmizí ze vstupů, ostatní diktáty zůstanou', function () {
    [$a, $b] = Companies::two();
    $from = People::create($a, 'Jana H.', '+420777000222');
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $other = People::create($a, 'Petr Malý', '+420777000333');
    dictated($a, saidPerson($from, 'Horák'), 'Horák');
    dictated($a, saidPerson(strtoupper($into), 'Horák'), 'Horák');
    dictated($a, saidPerson($into, 'Horák'), 'Horák', 'questions');
    dictated($a, saidPerson($into, 'Horák'), 'Horák', 'corrections');
    $theirOwn = dictationInvocations($a);
    dictated($a, saidPerson($other, 'Malý'), 'Malý');
    dictated($a, saidPerson(null, 'Horák'), 'Horák');
    $foreignPerson = People::create($b, 'Jana Horáková', '+420777000111');
    dictated($b, saidPerson($foreignPerson, 'Horák'), 'Horák');
    People::merge($a, $from, $into);
    [$before, $foreign] = [dictationInvocations($a), dictationInvocations($b)];
    $dictations = fn (): array => CompanyContext::run($a->id, fn () => DB::table('dictations')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all());
    $stored = $dictations();

    expect(CompanyActions::run($a, new ErasePerson($into), actor: Actor::tradesman($a->id, (string) Str::uuid7()))->ok())->toBeTrue();

    $after = dictationInvocations($a);
    $redacted = array_intersect_key($after, $theirOwn);
    expect($redacted)->toHaveCount(20)
        ->and(array_unique(array_column($redacted, 'type')))->toEqualCanonicalizing(DICTATION_COMMANDS)
        ->and(array_diff_key($after, $theirOwn))->toBe(array_diff_key($before, $theirOwn))
        ->and(dictationInvocations($b))->toBe($foreign)
        ->and($dictations())->toBe($stored)
        ->and(json_encode($redacted, JSON_UNESCAPED_UNICODE))->not->toContain('Horák')->not->toContain(strtoupper($into));
    foreach ($redacted as $id => $row) {
        expect($row)->toEqual([...$before[$id], 'input' => [...$before[$id]['input'], ...array_fill_keys($row['type']::personalInput(), null)]]);
    }
});
