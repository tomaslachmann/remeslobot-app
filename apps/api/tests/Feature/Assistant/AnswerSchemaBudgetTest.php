<?php

use App\Domain\Ai\SchemaBudget;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\TurnTools;
use Tests\Support\Assistant\AnswerCatalogTool;

/*
 * Rozpočet schémat se schématem odpovědi (#627): request s nástroji a vynucené volání se schématem odpovědi
 * (bez strict nástrojů, #216) se počítají každý zvlášť; sečtení obojího by limit unionů překročilo.
 */

it('nástroj a schéma odpovědi v jednom requestu by limit unionů překročily, proto se počítají zvlášť', function () {
    $answer = new AnswerCatalogTool('answer_catalog', unions: 6);
    $tools = new TurnTools([$answer]);

    // 6 + 6 = 12 > 10 v jednom requestu; každý z requestů pro sebe se vejde.
    expect(SchemaBudget::of([$answer->definition()], $tools->answerSchema($answer))->violations())->toBe(['12 union parametrů (nullable pole včetně), nejvýš 10'])
        ->and($tools->budget(AssistantMode::Customer)->unionParameters)->toBe(6)
        ->and($tools->answerBudgets(AssistantMode::Customer)['answer_catalog']->unionParameters)->toBe(6);
});

it('vynucené volání se počítá jen se schématem, strict nástroje (i další) se k němu nepřičítají; režim bez nástroje na odpověď nic', function () {
    $tools = new TurnTools([new AnswerCatalogTool('answer_catalog', unions: 6, strict: false), new AnswerCatalogTool('other_answer', unions: 5, strict: false)]);
    $budgets = $tools->answerBudgets(AssistantMode::Customer);

    expect(array_map(fn (SchemaBudget $budget) => [$budget->strictTools, $budget->unionParameters], $budgets))->toBe(['answer_catalog' => [0, 6], 'other_answer' => [0, 5]])
        ->and($tools->answerBudgets(AssistantMode::Dictation))->toBe([]);
});

it('strict nástroj na odpověď nad limit unionů je chyba registrace', function () {
    expect(fn () => new TurnTools([new AnswerCatalogTool('answer_catalog', unions: 11)]))
        ->toThrow(LogicException::class, 'Nástroje režimu customer se nevejdou do rozpočtu schémat: 11 union parametrů (nullable pole včetně), nejvýš 10.');
});

it('nestrict nástroj na odpověď nad limit unionů projde requestem s nástroji, ale vynucené volání ho odhalí', function () {
    expect(fn () => new TurnTools([new AnswerCatalogTool('answer_catalog', unions: 11, strict: false)]))
        ->toThrow(LogicException::class, 'Vynucená odpověď answer_catalog režimu customer se nevejde do rozpočtu schémat: 11 union parametrů (nullable pole včetně), nejvýš 10.');
});

it('každý z více nástrojů na odpověď v režimu se kontroluje, ne jen první', function () {
    expect(fn () => new TurnTools([new AnswerCatalogTool('a_answer', unions: 2, strict: false), new AnswerCatalogTool('b_answer', unions: 11, strict: false)]))
        ->toThrow(LogicException::class, 'Vynucená odpověď b_answer režimu customer se nevejde');
});

it('reply_customer má jako schéma odpovědi své parametry a vejde se v obou requestech', function () {
    $reply = app(ReplyCustomerTool::class);
    $tools = app(TurnTools::class);
    $forced = $tools->answerBudgets(AssistantMode::Customer)[ReplyCustomerTool::NAME];
    $customer = $tools->budget(AssistantMode::Customer);

    expect($tools->answerSchema($reply)->name)->toBe(ReplyCustomerTool::NAME)
        ->and($tools->answerSchema($reply)->schema)->toBe($reply->definition()->parametersSchema)
        // Otisk velikosti vynucené odpovědi, ne strop: ten hlídá violations() proti MAX_SCHEMA_SIZE. 61 = navíc druh
        // tvrzení `invoice_lines` (#635, PR #2099), který zvětšil i katalog režimu customer na živě ověřených 87.
        // 62 = navíc téma `payment` ve výčtu `topic_kind` (#1522, PR #2218), katalog režimu customer 88.
        // Katalog režimu customer na stropu být nemusí (#2331: `suggest_other_time` už není strict), přes strop nesmí.
        ->and($forced->schemaSize)->toBe(62)
        ->and($forced->violations())->toBe([])
        ->and($customer->schemaSize)->toBeLessThanOrEqual(SchemaBudget::MAX_SCHEMA_SIZE)
        ->and($customer->violations())->toBe([]);
});
