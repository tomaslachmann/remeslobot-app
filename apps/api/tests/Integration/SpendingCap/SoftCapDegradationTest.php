<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Text;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentencePreparation;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ConversationSummaryComposer;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Domain\SpendingCap\Degradations\ChangeSentence\ChangeSentenceDegradation;
use App\Domain\SpendingCap\Degradations\ConversationSummary\ConversationSummaryDegradation;
use App\Domain\SpendingCap\Degradations\Degradation;
use App\Domain\SpendingCap\Degradations\Degradations;
use App\Domain\SpendingCap\Degradations\EveningBriefing\EveningBriefingDegradation;
use App\Domain\SpendingCap\Degradations\LiveDictation\LiveDictationDegradation;
use App\Domain\SpendingCap\Degradations\MemoryConsolidation\MemoryConsolidationDegradation;
use App\Domain\SpendingCap\ReducedMode\ReducedModeInEffect;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanySpends;
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Conversation\ConversationSummaries;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\Conversations;
use Tests\Support\Dictation\DictationApi;
use Tests\Support\Dictation\DictationReplies;
use Tests\Support\Proposals;

/*
 * Degradace nad měkkým stropem útraty firmy (ADR 0042, návrh §1.6, K6; #1119): živost diktátu,
 * věta o změnách z tahu a shrnutí rozhovoru model nevolají a zbude finální průchod, věta z kódu
 * a záznamy. Stav stropu čte skutečný port `SpendingCap` nad útratou firmy po dnech (strop od
 * 100 Kč včetně, tvrdý od 300 Kč). Model je fake.
 */

uses(CleanDatabase::class);

/**
 * Dotazy SQL na tabulku `$table`, které proběhly během `$run`.
 *
 * @return list<string>
 */
function softCapQueriesOn(string $table, Closure $run): array
{
    $queries = [];
    $listening = true;
    DB::listen(function (QueryExecuted $query) use (&$queries, &$listening, $table): void {
        if ($listening && str_contains($query->sql, $table)) {
            $queries[] = $query->sql;
        }
    });
    $run();
    $listening = false;

    return $queries;
}

it('registr: každá degradace jede jen pod měkkým stropem', function () {
    $degradations = app(Degradations::class);

    expect($degradations->names())->toEqualCanonicalizing([
        LiveDictationDegradation::NAME, ChangeSentenceDegradation::NAME, ConversationSummaryDegradation::NAME, MemoryConsolidationDegradation::NAME, EveningBriefingDegradation::NAME,
    ])->and(array_map(fn (Degradation $degradation) => [$degradation->runsAt(SpendingCapState::Below), $degradation->runsAt(SpendingCapState::Soft), $degradation->runsAt(SpendingCapState::Hard)], $degradations->all()))
        ->each->toBe([true, false, false]);
});

it('neznámá útrata (chybí kurz ČNB): stav je soft a žádná degradace nejede, úsporný režim ale neplatí', function () {
    $company = Companies::create('Bez kurzu');
    CompanySpends::spent($company, (string) $company->today(), 50 * CompanySpends::MICRO_USD_PER_CROWN_AT_20);

    $state = CompanyContext::run($company->id, fn () => app(SpendingCap::class)->state($company->id));

    expect($state)->toBe(SpendingCapState::Soft)->and($state->extrasPaused())->toBeTrue()
        ->and(array_map(fn (Degradation $degradation) => $degradation->runsAt($state), app(Degradations::class)->all()))->each->toBeFalse()
        ->and(app(ReducedModeInEffect::class)->for($company->id))->toBeFalse();
});

describe('diktát', function () {
    beforeEach(function () {
        ['token' => $this->token, 'company' => $this->companyId] = CompanyDetailsApi::owner($this);
        $this->company = Companies::find($this->companyId);
    });

    it('po překročení stropu vrátí další okno not_live, model ho nezpracuje a blok dokončí finální průchod', function (int $crowns) {
        $model = FakeModel::swap([DictationReplies::router('appointment', null)]);
        $id = DictationApi::started($this, $this->token, $this->companyId);
        DictationApi::window($this, $this->token, $this->companyId, $id, 1, ['zaměření'])->assertJsonPath('outcome', 'processed');
        CompanySpends::spentToday($this->company, $crowns);

        $late = DictationApi::window($this, $this->token, $this->companyId, $id, 2, ['zaměření', 'koupelna']);

        $late->assertOk()->assertJson(['outcome' => 'not_live', 'live' => false, 'last_seq' => 2]);
        expect($model->prompts())->toHaveCount(1);

        $model->push(DictationReplies::appointment(['changes' => [['slot' => 'about', 'value' => DictationReplies::about('koupelna')]]]));
        DictationApi::finish($this, $this->token, $this->companyId, $id)->assertOk()->assertJson(['finished' => true, 'live' => false]);
        $final = $model->prompts()[1]->messages[0]->content[0];
        expect($model->prompts())->toHaveCount(2)
            ->and($final instanceof Text ? json_decode($final->text, true)['final_pass'] : null)->toBeTrue();
    })->with([
        'přesně měkký strop' => [100],
        'tvrdý strop' => [300],
    ]);

    it('pod měkkým stropem okno zpracuje živě', function () {
        $model = FakeModel::swap([DictationReplies::router('appointment', null)]);
        CompanySpends::spentToday($this->company, 99);
        $id = DictationApi::started($this, $this->token, $this->companyId);

        DictationApi::window($this, $this->token, $this->companyId, $id, 1, ['zaměření'])->assertOk()->assertJson(['outcome' => 'processed', 'live' => true]);
        expect($model->prompts())->toHaveCount(1);
    });

    it('po vyčerpání levných mezí strop útraty vůbec nečte', function () {
        $this->travelTo('2026-11-09 08:00:00');
        FakeModel::swap();
        $id = DictationApi::started($this, $this->token, $this->companyId);
        $this->travelTo('2026-11-09 08:03:00');

        $reads = softCapQueriesOn('company_spend_days', fn () => DictationApi::window($this, $this->token, $this->companyId, $id, 1, ['zaměření'])->assertJson(['outcome' => 'not_live', 'live' => false]));

        expect($reads)->toBe([]);
    });

    it('diktát začatý nad stropem hlásí, že živý není', function () {
        CompanySpends::spentToday($this->company, 100);

        DictationApi::start($this, $this->token, $this->companyId)->assertOk()->assertJson(['live' => false]);
    });
});

describe('rozhovor řemeslníka', function () {
    beforeEach(function () {
        $this->company = Companies::create('Hájek podlahy');
        $this->userId = Proposals::tradesman($this->company);
        RecordingStream::install();
    });

    it('věta o změnách nad stropem nevznikne a pokus nespotřebuje; pod stropem ji složí tah', function () {
        $model = FakeModel::swap([ChangeSentences::reply('Od rána: zítra v 9:00 máš Novákovou.')]);
        Conversations::assistantText($this->company, $this->userId, 'Zítra v 9:00 Nováková.');
        CompanySpends::spentToday($this->company, 100);

        $over = app(ChangeSentencePreparation::class)->prepare($this->company->id, $this->userId, 1);

        expect($over)->toBeNull()
            ->and(ChangeSentences::prompts($model))->toBe([])
            ->and(ChangeSentences::kept($this->company->id, $this->userId))->toBeNull();

        // Nový měsíc: útrata spadne pod strop a jediný povolený pokus je pořád k dispozici.
        CompanySpends::table()->delete();
        expect(app(ChangeSentencePreparation::class)->prepare($this->company->id, $this->userId, 1))->toBe('Od rána: zítra v 9:00 máš Novákovou.')
            ->and(ChangeSentences::prompts($model))->toHaveCount(1);
    });

    it('věta o změnách připravená před stropem platí i nad ním', function () {
        $model = FakeModel::swap([ChangeSentences::reply('Od rána: zítra v 9:00 máš Novákovou.')]);
        Conversations::assistantText($this->company, $this->userId, 'Zítra v 9:00 Nováková.');
        expect(ChangeSentences::prepare($this->company->id, $this->userId))->toBe('Od rána: zítra v 9:00 máš Novákovou.');
        CompanySpends::spentToday($this->company, 100);

        expect(ChangeSentences::prepare($this->company->id, $this->userId))->toBe('Od rána: zítra v 9:00 máš Novákovou.')
            ->and(ChangeSentences::prompts($model))->toHaveCount(1);
    });

    it('shrnutí nad stropem nečte záznamy a starší shrnutí platí dál', function () {
        $model = FakeModel::swap();
        ConversationSummaries::keep($this->company->id, $this->userId, 1, 25);
        Conversations::assistantTexts($this->company, $this->userId, 60);
        CompanySpends::spentToday($this->company, 100);

        $reads = softCapQueriesOn('conversation_entries', fn () => ConversationSummaries::compose($this->company->id, $this->userId));

        $kept = ConversationSummaries::kept($this->company->id, $this->userId);
        expect($reads)->toBe([])
            ->and(ConversationSummaries::prompts($model))->toBe([])
            ->and([$kept?->from_seq, $kept?->to_seq, $kept?->text])->toBe([1, 25, 'Řešili jste dlažbu.']);
    });

    it('shrnutí rozhovoru nad stropem nevznikne a záznamy zůstanou; pod stropem ho model složí', function () {
        $model = FakeModel::swap([ConversationSummaries::reply('Řešili jste dlažbu.')]);
        Conversations::assistantTexts($this->company, $this->userId, ConversationSummaryComposer::THRESHOLD);
        CompanySpends::spentToday($this->company, 100);

        ConversationSummaries::compose($this->company->id, $this->userId);

        expect(ConversationSummaries::prompts($model))->toBe([])
            ->and(ConversationSummaries::kept($this->company->id, $this->userId))->toBeNull()
            // Pokus z denního stropu shrnutí se nad stropem útraty nespotřeboval.
            ->and(RateLimiter::attempts("conversation_summary:{$this->company->id}:{$this->userId}"))->toBe(0);

        CompanySpends::table()->delete();
        ConversationSummaries::compose($this->company->id, $this->userId);

        expect(array_map(fn (Prompt $prompt) => $prompt->purpose, ConversationSummaries::prompts($model)))->toBe([ConversationSummaryComposer::PURPOSE])
            ->and(ConversationSummaries::kept($this->company->id, $this->userId)?->text)->toBe('Řešili jste dlažbu.');
    });
});
