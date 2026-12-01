<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * `ask_for_decision` (#715): v rozhovoru s řemeslníkem se parťák ptá vlastním nástrojem. Řemeslník
 * dostane otázku větou s odpověďmi na ťuknutí; o zákazníkovi ani o čekajících otázkách nástroj nemluví.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(fn () => TradesmanTurns::install());

/** @return list<Proposal> otázky firmy scény */
function decisionQuestions(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'question')->get()->all());
}

it('v tahu řemeslníka model dostane ask_for_decision a z volání vznikne otázka s odpověďmi', function () {
    $scene = Appointments::scene();
    $input = ['topic_kind' => 'other', 'question' => 'Kterou Novákovou myslíš?', 'options' => ['Janu', 'Marii']];
    $model = TradesmanTurns::ask($scene, 'Kdy jsem byl u Novákové?', [Reply::withToolCall(AskForDecisionTool::NAME, $input, id: 'call_ask'), Reply::withText('Dej vědět.')]);

    $tools = array_map(fn ($tool) => $tool->name, $model->prompts()[0]->tools);
    $questions = decisionQuestions($scene);

    expect($tools)->toContain(AskForDecisionTool::NAME)->not->toContain(AskTradesmanTool::NAME)
        ->and($questions)->toHaveCount(1)
        ->and($questions[0]->payload)->toBe(['kind' => 'text', 'text' => 'Kterou Novákovou myslíš?', 'options' => ['Janu', 'Marii'], 'topic_kind' => 'other'])
        ->and($questions[0]->status)->toBe(ProposalStatus::Pending);
});

it('po položení otázky dostane model větu svého nástroje, ne větu z rozhovoru se zákazníkem', function () {
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Kdy jsem byl u Novákové?', [Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Kterou myslíš?'], id: 'call_ask'), Reply::withText('Dej vědět.')]);

    expect(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain(AskForDecisionTool::ASKED)->not->toContain(AskTradesmanTool::ASKED)
        ->and(mb_strtolower(AskForDecisionTool::ASKED))->not->toContain('řemeslník');
});

it('nástroj nemluví o zákazníkovi a nemá odkazy na čekající otázky', function () {
    $definition = app(TurnTools::class)->get(AskForDecisionTool::NAME)->definition();
    $schema = json_decode($definition->parametersSchema, true, flags: JSON_THROW_ON_ERROR);
    $text = mb_strtolower($definition->description.$definition->parametersSchema);

    expect(array_keys($schema['properties']))->toBe(['question', 'options', 'topic_kind'])
        ->and($schema['required'])->toBe(['question', 'topic_kind'])
        ->and($text)->not->toContain('zákazn')
        ->and($text)->not->toContain('replaces')
        ->and($text)->not->toContain('waiting_for');
});

it('odkaz na čekající otázku v tahu řemeslníka nic nenahradí: vznikne obyčejná otázka', function () {
    $scene = Appointments::scene();
    $id = '00000000-0000-4000-8000-000000000001';
    BlindFake::knows($id, 'test posílá vymyšlený odkaz schválně: nástroj pole replaces a waiting_for nemá a má je ignorovat');
    TradesmanTurns::ask($scene, 'Kdy jsem byl u Novákové?', [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Kterou myslíš?', 'replaces' => $id, 'waiting_for' => $id], id: 'call_ask'),
        Reply::withText('Dej vědět.'),
    ]);

    $questions = decisionQuestions($scene);

    expect($questions)->toHaveCount(1)
        ->and($questions[0]->payload['text'])->toBe('Kterou myslíš?')
        ->and($questions[0]->supersedes_id)->toBeNull();
});

it('volání bez question otázku nepoloží', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy jsem byl u Novákové?', [Reply::withToolCall(AskForDecisionTool::NAME, ['options' => ['Ano']], id: 'call_ask'), Reply::withText('Nejde to.')]);

    expect(decisionQuestions($scene))->toBe([]);
});

it('stejná otázka v tahu řemeslníka: odmítnutí already_pending bez rady na waiting_for, ten režim čekající otázky nevidí (#226)', function () {
    $scene = Appointments::scene();
    $ask = fn (string $id) => Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Kterou Novákovou myslíš?'], id: $id);
    TradesmanTurns::ask($scene, 'Kdy jsem byl u Novákové?', [$ask('call_first'), Reply::withText('Dej vědět.')]);

    $model = TradesmanTurns::ask($scene, 'A kdy u Novákové?', [$ask('call_again'), Reply::withText('Dej vědět.')]);
    [$waiting] = decisionQuestions($scene);
    $result = json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE);

    expect(decisionQuestions($scene))->toHaveCount(1)
        ->and($result)->toContain(sprintf(TurnQuestion::ALREADY_PENDING, $waiting->id))->not->toContain('waiting_for');
});

it('bez topic_kind otázka nevznikne: pojistka jedno rozhodnutí, jedna karta by se obešla', function () {
    $scene = Appointments::scene();
    $model = TradesmanTurns::ask($scene, 'Kdy jsem byl u Novákové?', [Reply::withToolCall(AskForDecisionTool::NAME, ['question' => 'Kterou myslíš?'], id: 'call_ask'), Reply::withText('Dej vědět.')]);

    expect(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain('topic_kind')
        ->and(decisionQuestions($scene))->toBe([]);
});
