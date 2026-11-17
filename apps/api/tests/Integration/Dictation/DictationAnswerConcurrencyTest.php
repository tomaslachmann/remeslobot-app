<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\AppProcess;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Dictation\DictationCorrections;

/*
 * Souběžné odpovědi na otázky po domluvení (#1149): odpověď zapisuje blok, opravy a otázky pod zámkem
 * řádku diktátu, takže se dvě odpovědi neperou. Test drží zámek, pustí dvě odpovědi ve dvou procesech
 * a počká, až obě na zámek čekají; po uvolnění se žádná odpověď neztratí a na tutéž otázku uspěje
 * jen jedna. Model je fake a odpověď ho nevolá.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
});

/**
 * Pustí odpovědi „nic neměnit“ na otázky `$questions` souběžně, každou ve vlastním procesu, zatímco
 * test drží zámek řádku diktátu. Vrátí výstup každého procesu: `ok`, nebo kód odmítnutí.
 *
 * @param  list<array<string, mixed>>  $questions
 * @return list<string>
 */
function concurrentAnswers(object $test, string $dictationId, array $questions): array
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        $owner->select('select id from dictations where id = ? for update', [$dictationId]);
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'dictation_answer_test'");
            $question = json_decode($argv[4], true);
            try {
                App\Support\Tenancy\UserContext::run($argv[2], fn () => app(App\Domain\Dictation\Dictations::class)->answer(
                    App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), $argv[3], $question['slots'], $question['correction'], null, null, $argv[5],
                ));
                echo 'ok';
            } catch (App\Domain\Actions\Rejection $rejection) {
                echo $rejection->reasonCode;
            }
            PHP;
        foreach ($questions as $question) {
            $processes[] = AppProcess::start($script, [$test->company, $test->user->id, $dictationId, json_encode($question, JSON_THROW_ON_ERROR), (string) Str::uuid7()]);
        }
        // Obě odpovědi musí současně čekat na zámek řádku diktátu.
        AppProcess::waitUntilBlocked('dictation_answer_test', count($processes), $processes);
    } finally {
        $owner->rollBack();
    }

    return array_map(function (Process $process): string {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));

        return trim($process->getOutput());
    }, $processes);
}

it('dvě souběžné odpovědi na různé otázky: obě se zapíšou a otázky nezůstanou', function () {
    $finished = DictationCorrections::inTwoSegments($this);

    $results = concurrentAnswers($this, (string) $finished->json('id'), $finished->json('questions'));

    expect($results)->toBe(['ok', 'ok'])
        ->and(DictationCorrections::stored($this->company))->toBe([])
        ->and(DictationCorrections::storedQuestions($this->company))->toBe([]);
});

it('dvě souběžné odpovědi na tutéž otázku: uspěje jen jedna, druhá je question_not_open', function () {
    $finished = DictationCorrections::inTwoSegments($this);
    $question = $finished->json('questions.0');

    $results = concurrentAnswers($this, (string) $finished->json('id'), [$question, $question]);
    sort($results);

    expect($results)->toBe(['ok', 'question_not_open'])
        ->and(array_column(DictationCorrections::storedQuestions($this->company), 'correction'))->toEqual([$finished->json('questions.1.correction')]);
});
