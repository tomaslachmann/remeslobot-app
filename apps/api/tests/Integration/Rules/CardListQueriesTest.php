<?php

use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Rooms\InitiatedBy;
use Illuminate\Support\Facades\DB;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Kolik dotazů přidá do výpisu karet jedna karta se zprávou dalšímu zákazníkovi (#2537, review #2570 L1). Trasa zprávy, volby
 * i důvod dotazu se opírají o totéž ověření a tytéž dohody: ve výpisu se udělají jednou.
 */

uses(CleanDatabase::class);

/** Kolik dotazů přidala jedna karta, než výpis znal střet dohod (main před #2570). */
const CARD_QUERIES_BEFORE = 78;

afterEach(fn () => Outbound::resetClock());

it('výpis karet se zprávami nestojí víc dotazů než dřív a dohody nečte pro každou kartu', function (bool $crossing) {
    ['company' => $company, 'agreed' => $agreed] = QuoteFollowUps::scene();
    ['token' => $token, 'user' => $user] = CompanyDetailsApi::owner($this);
    Companies::addMember($company, $user);
    if ($crossing) {
        Rules::id(Rules::agree($company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']));
    } else {
        Rules::id(Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages'], supersedes: $agreed['messages']));
    }
    $card = function (int $at) use ($company, $crossing): void {
        $phone = sprintf('+420602111%03d', $at);
        $person = People::create($company, "Zákazník {$at}", $phone);
        $room = Rooms::sms($company, $phone, 'Dobrý den.');
        if ($crossing) {
            Rules::id(Rules::agree($company, 'autonomy', 'person', $person, Rules::COMPOSED, ['level' => 'act']));
        }
        $call = CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => 'Dobrý den, přijedeme v osm.', 'topic' => 'messages'], null, OwnTextReply::NAME);
        Proposals::approval($company, (string) $room->roomId, ['type' => $call->name, 'input' => $call->input]);
    };
    /** @return array{int, int} všechny dotazy a čtení dohod */
    $queries = function (int $cards) use ($company, $token, $crossing): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $listed = $this->withToken($token)->getJson("/api/companies/{$company->id}/proposals")->assertOk()->json('proposals');
        DB::disableQueryLog();
        $log = array_column(DB::getQueryLog(), 'query');
        expect($listed)->toHaveCount($cards)
            ->and(array_filter(array_column($listed, 'asks_because')))->toHaveCount($crossing ? $cards : 0);

        return [count($log), count(array_filter($log, fn (string $query): bool => str_contains($query, 'from rule_versions')))];
    };

    $card(1);
    [$one, $rules] = $queries(1);
    array_map($card, range(2, 6));
    [$six, $rulesOfSix] = $queries(6);

    expect(($six - $one) / 5)->toBeLessThanOrEqual(CARD_QUERIES_BEFORE)
        ->and($rulesOfSix)->toBe($rules);
})->with(['bez střetu' => [false], 'se střetem' => [true]]);

it('výpis karet dohod nestojí víc dotazů, ať má vlastní dohodu jeden zákazník, nebo dvacet', function (int $cards) {
    ['company' => $company, 'room' => $room] = QuoteFollowUps::scene();
    ['token' => $token, 'user' => $user] = CompanyDetailsApi::owner($this);
    Companies::addMember($company, $user);
    $customer = function (int $at) use ($company): void {
        $person = People::create($company, "Zákazník {$at}", sprintf('+420602111%03d', $at));
        Jobs::create($company, $person, "Zakázka {$at}");
        // S dohodou o termínech se karta nekříží, takže projde všechny lidi.
        Rules::id(Rules::agree($company, 'autonomy', 'person', $person, Rules::COMPOSED, ['level' => 'ask', 'area' => 'papers']));
    };
    foreach (range(1, $cards) as $ignored) {
        Proposals::approval($company, $room, ['type' => AgreeRuleCommand::NAME, 'input' => ['kind' => 'never_initiate', 'scope_type' => 'company', 'sentence' => 'Sama nezahajuj zprávy.', 'params' => ['forbids' => true, 'topic' => 'messages']]], text: null);
    }
    $queries = function () use ($company, $token, $cards): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $listed = $this->withToken($token)->getJson("/api/companies/{$company->id}/proposals")->assertOk()->json('proposals');
        DB::disableQueryLog();
        expect($listed)->toHaveCount($cards);

        return count(DB::getQueryLog());
    };

    $customer(1);
    $one = $queries();
    array_map($customer, range(2, 20));

    expect($queries())->toBe($one);
})->with(['jedna karta' => [1], 'čtyři karty' => [4]]);
