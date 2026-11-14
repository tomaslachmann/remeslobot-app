<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\TurnTools;
use Tests\Support\Assistant\AnswerCatalogTool;
use Tests\Support\Assistant\StrictCatalogTool;

/*
 * Rozpočet schémat se schématem odpovědi (#627): request s nástroji a vynucené volání se schématem odpovědi
 * (bez strict nástrojů, #216) se počítají každý zvlášť; sečtení obojího by limit unionů překročilo.
 */

it('request s nástroji a schématem odpovědi se počítá dohromady, překročení unionů se odhalí', function () {
    $answer = new AnswerCatalogTool(6);
    $tools = new TurnTools([$answer]);

    // Nástroj 6 + schéma odpovědi 6 = 12 > 10, přestože každé samo se vejde.
    expect($tools->budget(AssistantMode::Customer)->violations())->toBe([])
        ->and($tools->budget(AssistantMode::Customer, $answer->answerSchema())->violations())->toBe(['12 union parametrů (nullable pole včetně), nejvýš 10']);
});

it('vynucené volání se počítá jen se schématem odpovědi, strict nástroje se k němu nepřičítají', function () {
    $tools = new TurnTools([new AnswerCatalogTool(6), new StrictCatalogTool('other')]);
    $budget = $tools->answerBudget(AssistantMode::Customer);

    expect($budget->unionParameters)->toBe(6)
        ->and($budget->strictTools)->toBe(0)
        ->and($budget->violations())->toBe([])
        ->and($tools->answerBudget(AssistantMode::Dictation))->toBeNull();
});

it('schéma odpovědi nad limit unionů je chyba registrace i bez dalších nástrojů', function () {
    expect(fn () => new TurnTools([new AnswerCatalogTool(11)]))
        ->toThrow(LogicException::class, 'Nástroje režimu customer se nevejdou do rozpočtu schémat: 11 union parametrů (nullable pole včetně), nejvýš 10.');
});

it('reply_customer vydává jako schéma odpovědi totéž schéma, které má jako nástroj, a vejde se do rozpočtu', function () {
    $reply = app(ReplyCustomerTool::class);
    $tools = app(TurnTools::class);

    expect($reply->answerSchema()->name)->toBe(ReplyCustomerTool::NAME)
        ->and($reply->answerSchema()->schema)->toBe($reply->definition()->parametersSchema)
        ->and($tools->answerBudget(AssistantMode::Customer)->violations())->toBe([])
        ->and($tools->budget(AssistantMode::Customer, $reply->answerSchema())->violations())->toBe([]);
});
