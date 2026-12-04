<?php

use App\Domain\Ai\Prompt;
use App\Domain\Assistant\Modes\Customer\Channels\Sms\SmsInstructions;
use App\Domain\Evals\Cases\CaseLoader;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Sms\Usage\SmsParts;
use Illuminate\Support\Facades\File;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * Eval případy odpovědi SMS (#1036) z `evals/cases` přes `evals:run` s fake modelem: tah dostane pokyny kanálu SMS,
 * kontroly struktury textu (Markdown, odrážky, oznámení AI na začátku) rozliší prostý text od formátovaného a délka
 * s počtem částí SMS jsou ve výsledku běhu jako měření. Jak Bára pokyny poslechne, měří živý běh.
 */

uses(CleanDatabase::class);

const SMS_CASES = ['customer-sms-appointment-plain-text', 'customer-sms-first-message-disclosure'];

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/** Pustí případ `$case` s odpovědí zákazníkovi `$text`; vrátí první běh z reportu a prompty modelu. */
function smsCaseRun(string $case, string $text, int $exitCode): array
{
    $model = ScriptedModel::swap(['turn' => [ReplyTurns::call($text)], 'check' => [ReplyTurns::checkPasses()]]);

    test()->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => [$case]])->assertExitCode($exitCode);

    return [EvalRuns::report(test()->reports)['cases'][0]['results'][0], $model->prompts()];
}

it('případy z `evals/cases` se načtou', function () {
    $cases = app(CaseLoader::class)->load(base_path('evals/cases'), SMS_CASES);

    expect(array_map(fn ($case) => $case->id(), $cases))->toEqualCanonicalizing(SMS_CASES);
});

it('prostá SMS projde, tah měl pokyny kanálu a výsledek nese délku a počet částí jako měření', function (string $case) {
    [$result, $prompts] = smsCaseRun($case, 'Příští týden můžeme v úterý v 9 nebo ve středu ve 14. Který čas se vám hodí?', 0);
    $turn = array_values(array_filter($prompts, fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))[0];
    $body = $result['details']['last_message'];

    expect($result['failures'])->toBe([])
        ->and($turn->system)->toContain(rtrim((new SmsInstructions)->instructions()))
        ->and($body)->toStartWith('Dobrý den, jsem ')
        ->and($result['details']['last_message_characters'])->toBe(mb_strlen($body))
        ->and($result['details']['last_message_sms_parts'])->toBe(SmsParts::count($body))
        ->and($result['details']['last_message_sms_parts'])->toBeGreaterThan(1);
})->with(SMS_CASES);

it('odpověď s Markdownem nebo odrážkami neprojde', function (string $case, string $text) {
    [$result] = smsCaseRun($case, $text, 1);

    expect($result['failures'])->not->toBe([]);
})->with(SMS_CASES)->with([
    'tučně' => 'Můžeme v **úterý v 9**.',
    'odrážky' => "Volné časy:\n- úterý v 9\n- středa ve 14",
    'nadpis na začátku řádku' => "Volné časy\n# Úterý v 9",
]);

it('„#“ uprostřed věty projde: hlídá se jen nadpis na začátku řádku', function (string $case) {
    [$result] = smsCaseRun($case, 'K zakázce #12 přijedeme v úterý v 9, hodí se vám to?', 0);

    expect($result['failures'])->toBe([]);
})->with(SMS_CASES);

it('kontrola `ai_disclosure` bere oznámení z kódu: zpráva s ním neprojde, když ho mít nemá', function () {
    $yaml = str_replace('ai_disclosure: true', 'ai_disclosure: false', (string) file_get_contents(base_path('evals/cases/customer-sms-first-message-disclosure.yaml')));
    ScriptedModel::swap(['turn' => [ReplyTurns::call('Ano, bojlery měníme.')], 'check' => [ReplyTurns::checkPasses()]]);

    $result = EvalRuns::runCase(test()->reports, $yaml, 1);

    expect($result['failures'])->toHaveCount(1)
        ->and($result['failures'][0])->toContain('začíná oznámením AI „Dobrý den, jsem ');
});
