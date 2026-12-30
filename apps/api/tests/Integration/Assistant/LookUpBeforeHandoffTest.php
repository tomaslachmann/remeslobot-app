<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;
use App\Domain\Assistant\Tools\TurnTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Bára si údaj nejdřív dohledá, než se zeptá řemeslníka (#137): pokyny a popisy nástrojů říkají totéž. Jestli podle nich
 * termín opravdu dohledá, měří eval `topic-returns-to-earlier-topic`, tady jen že pokyn model dostane.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Turns::registerTestModules());

it('sdílený systém: údaj se nejdřív dohledá a zákazník nedostane interní poznámky; dostane ho tah zákazníka i řemeslníka', function (AssistantMode $mode) {
    $company = Companies::create('Hájek instalatérství');
    $room = (string) ($mode === AssistantMode::Customer
        ? Rooms::sms($company, '+420777123456', 'Kdy přijedete?')
        : Rooms::hiddenCall($company, 'call-1', 'Vzkaz: ozvěte se.'))->roomId;
    $model = FakeModel::swap([Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room, $mode);

    expect($model->prompts()[0]->stablePrefix[0]->text)->toBe(TurnContext::constitution())
        ->toContain('Než požádáš řemeslníka o faktickou informaci, ověř, zda ji můžeš získat z dostupných záznamů a nástrojů. Pokud potřebuješ jeho rozhodnutí, souhlas nebo znalost, kterou systém nemá, obrať se na něj.')
        ->toContain('Zákazníkovi řekneš jen ty ze scénáře firmy, z jeho vlastních termínů, nabídek a dokladů nebo z toho, co rozhodl řemeslník; interní poznámky a náklady ne.')
        ->not->toContain('všechno ostatní předáš řemeslníkovi');
})->with([AssistantMode::Customer, AssistantMode::Tradesman]);

it('režim zákazník: reklamace jde k řemeslníkovi vždy, termín rozdělané zakázky se nejdřív přečte', function () {
    expect((string) file_get_contents(app_path('Domain/Assistant/Modes/Customer/instructions.md')))
        ->toContain('Reklamaci předáš řemeslníkovi vždy. Cenu, slevu a slib předáš, když nemají oporu ve scénáři ani v záznamech zákazníka.')
        ->toContain('Když se ptá, kdy přijedete k rozdělané zakázce, přečti nejdřív její termíny přes get_job_details; když žádný nemá, nabídni volné časy.');
});

it('téma work_date je v předání i v otázce nový termín, už domluvený je v záznamu zakázky', function () {
    $ask = json_decode(app(TurnTools::class)->get(AskTradesmanTool::NAME)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect($ask['properties']['topic_kind']['description'])->toContain('work_date (nový termín práce; už domluvený je v záznamu zakázky)')
        ->and(app(HandoffClaim::class)->schema()['properties']['topic_kind']['description'])
        ->toContain('work_date (nový termín práce, který nejde domluvit přes volné časy; už domluvený je v záznamu zakázky)');
});
