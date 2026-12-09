<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\AskForDecision\InAnswer\QuestionInAnswer;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use Tests\Support\Appointments;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Drawer\SummedRecordKind;
use Tests\TestCase;

/*
 * Otázka s tlačítky po výtce kontroly částek (#1889, zakladatel 9. 12. 2026: „Ano, opravit (Doporučeno)“). Otázka
 * z `ask_for_decision` jde kontrolou částek s odpovědí; když v ní kontrola najde částku bez opory, výtka to řekne
 * a Bára smí otázku položit znovu. Do odpovědi jde poslední otázka; v rámci jednoho pokusu dál jedna.
 * Kontrola běží díky paměti nástrojů z první zprávy (výpis dlužníků), tah nesčítá, takže otázka tlačítka mít smí.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | nález v otázce, Bára ji po výtce položí znovu bez částky | řemeslník dostane novou otázku i s tlačítky |
 * | výtka odpovědi s otázkou / bez otázky | doplněk o otázce jen u odpovědi s otázkou |
 * | po výtce i nová otázka s částkou bez opory | náhradní věta bez otázky a bez tlačítek |
 * | po výtce dvě otázky v témže pokusu | druhá `ONE_PER_ANSWER`, platí první nová |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

/** Scéna s dlužníky a první zpráva s výpisem: do druhé ho přehraje paměť nástrojů, takže kontrola částek běží. */
function rebukeQuestionScene(TestCase $test): Appointments
{
    ['scene' => $scene] = RecordTools::scene();
    SummedRecordKind::register(['Adam Novák' => 'payer-net', 'Bedřich Novák' => 'cash']);
    app()->forgetInstance(TurnTools::class);
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();
    TimeTravel::to($test, '2026-09-01 10:00');
    TradesmanTurns::ask($scene, 'Kdo mi dluží?', [Reply::withToolCall(ListRecordsTool::NAME, ['kind' => SummedRecordKind::NAME], id: 'call_list'), Reply::withText('Dluží ti Adam a Bedřich.')]);
    Turns::drainEvents();
    TimeTravel::to($test, '2026-09-01 10:04');

    return $scene;
}

function rebukeQuestionAsk(string $question, string $id): Reply
{
    return Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => $question, 'options' => ['Pošli', 'Zatím ne']], id: $id);
}

/** @return list<Prompt> */
function rebukeQuestionChecks(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ConversationAnswerCheck::NAME));
}

/** Text odpovědi, jak ho dostala kontrola (`text` v podkladech). */
function rebukeQuestionCheckedText(Prompt $check): string
{
    $message = ReplyTurns::firstMessage($check);

    return json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR)['text'];
}

/** Výtka, kterou Bára dostala po první vrácené odpovědi. */
function rebukeQuestionRebuke(FakeModel $model, int $at): string
{
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $rebuke = array_last($turn[$at]->messages)->content[0];
    expect($rebuke)->toBeInstanceOf(Text::class);

    return $rebuke->text;
}

/** @return array<string, mixed> */
function rebukeQuestionLast(Appointments $scene): array
{
    $entries = TradesmanTurns::api($scene);

    return end($entries);
}

it('nález v otázce: po výtce Bára otázku položí znovu bez částky a řemeslník ji dostane i s tlačítky', function () {
    $scene = rebukeQuestionScene($this);
    $model = TradesmanTurns::ask($scene, 'Co s Adamem?', [
        rebukeQuestionAsk('Mám Adamovi poslat upomínku na 15 100 Kč?', 'call_first'),
        Reply::withText('Adam ti pořád dluží.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        rebukeQuestionAsk('Mám Adamovi poslat upomínku?', 'call_again'),
        Reply::withText('Adam ti pořád dluží.'),
        ReplyTurns::checkPasses(),
    ]);
    $checks = rebukeQuestionChecks($model);

    expect($model->remaining())->toBe(0)
        ->and(rebukeQuestionRebuke($model, 2))->toContain('15 100 Kč')->toEndWith(QuestionInAnswer::IN_REBUKE)
        ->and(ReplyTurns::results($model))->toBe([[QuestionInAnswer::ASKED, false], [QuestionInAnswer::ASKED, false]])
        ->and(rebukeQuestionCheckedText($checks[0]))->toBe("Adam ti pořád dluží.\n\nMám Adamovi poslat upomínku na 15 100 Kč?")
        ->and(rebukeQuestionCheckedText($checks[1]))->toBe("Adam ti pořád dluží.\n\nMám Adamovi poslat upomínku?")
        ->and(rebukeQuestionLast($scene))->toMatchArray(['text' => "Adam ti pořád dluží.\n\nMám Adamovi poslat upomínku?", QuickReplies::FIELD => ['Pošli', 'Zatím ne']]);
});

it('výtka odpovědi bez otázky o otázce nemluví', function () {
    $scene = rebukeQuestionScene($this);
    $model = TradesmanTurns::ask($scene, 'Kolik mi dluží?', [
        Reply::withText('Celkem ti dluží 15 100 Kč.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        Reply::withText('Dluží ti Adam a Bedřich.'),
        ReplyTurns::checkPasses(),
    ]);

    expect(rebukeQuestionRebuke($model, 1))->toContain('15 100 Kč')->not->toContain(QuestionInAnswer::IN_REBUKE);
});

it('druhý nález i po nové otázce: řemeslník dostane náhradní větu bez otázky a bez tlačítek', function () {
    $scene = rebukeQuestionScene($this);
    TradesmanTurns::ask($scene, 'Co s Adamem?', [
        rebukeQuestionAsk('Mám Adamovi poslat upomínku na 15 100 Kč?', 'call_first'),
        Reply::withText('Adam ti pořád dluží.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        rebukeQuestionAsk('Mám Adamovi poslat upomínku na 15 000 Kč?', 'call_again'),
        Reply::withText('Adam ti pořád dluží.'),
        ReplyTurns::checkFinds('15 000 Kč'),
    ]);

    expect(rebukeQuestionLast($scene))->toMatchArray(['text' => 'Tu částku ti teď s jistotou neřeknu, zkus se zeptat jinak.'])->not->toHaveKey(QuickReplies::FIELD);
});

it('po výtce platí dál jedna otázka na pokus: druhá v témže pokusu dostane ONE_PER_ANSWER a platí první nová', function () {
    $scene = rebukeQuestionScene($this);
    $model = TradesmanTurns::ask($scene, 'Co s Adamem?', [
        rebukeQuestionAsk('Mám Adamovi poslat upomínku na 15 100 Kč?', 'call_first'),
        Reply::withText('Adam ti pořád dluží.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        rebukeQuestionAsk('Mám Adamovi poslat upomínku?', 'call_again'),
        rebukeQuestionAsk('Mám mu i zavolat?', 'call_third'),
        Reply::withText('Adam ti pořád dluží.'),
        ReplyTurns::checkPasses(),
    ]);

    expect(array_column(ReplyTurns::results($model), 1))->toBe([false, false, true])
        ->and(ReplyTurns::results($model)[2][0])->toStartWith(QuestionInAnswer::ONE_PER_ANSWER)
        ->and(rebukeQuestionLast($scene))->toMatchArray(['text' => "Adam ti pořád dluží.\n\nMám Adamovi poslat upomínku?", QuickReplies::FIELD => ['Pošli', 'Zatím ne']]);
});
