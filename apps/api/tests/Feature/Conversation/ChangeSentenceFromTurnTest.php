<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceModel;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentencePreparation;
use App\Domain\Assistant\Modes\Tradesman\Changes\PrepareChangeSentence;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Conversation\Changes\ChangesSinceSeen;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Conversations;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Proposals;

/*
 * Šev 3 (#461, vize 5.1): když se od Minule něco stalo, řemeslník po otevření aplikace dostane
 * jednu větu, kterou tah `tradesman` složil předem nad seznamem změn a která jmenuje lidi a věci.
 * Na model se při otevření nečeká: dokud věta z tahu pro aktuální změny není, dostane větu z kódu
 * a o větu z tahu se požádá na pozadí. Věta sama není věc. Model je fake; kvalitu věty měří eval.
 */

beforeEach(function () {
    $this->travelTo('2026-11-09 08:15:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    $this->model = FakeModel::swap();
});

/** @return array<string, mixed> */
function sentenceDayPage(mixed $test): array
{
    $page = $test->withToken($test->token)->getJson("/api/companies/{$test->company}/conversation/day")->assertOk();
    ApiContract::matches($page, 'GET', '/companies/{company}/conversation/day');

    return $page->json();
}

function sentenceSeenUpTo(mixed $test, int $seq): TestResponse
{
    return $test->withToken($test->token)->putJson("/api/companies/{$test->company}/conversation/seen", ['seq' => $seq], IdempotencyKey::header());
}

/**
 * Řemeslník napíše zprávu a vidí ji (Minule 1), pak parťák udělá tři věci: odpověď, blok a otázku,
 * na kterou řemeslník ještě neodpověděl. Vrátí ID otázky.
 */
function threeThingsSinceSeen(mixed $test): string
{
    $test->withToken($test->token)->putJson("/api/companies/{$test->company}/conversation/messages/019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e70", ['text' => 'Ahoj.'])->assertOk();
    sentenceSeenUpTo($test, 1)->assertOk();
    $company = Companies::find($test->company);
    $question = Proposals::id(Proposals::raise($company, 'question', ['kind' => 'text', 'text' => 'Mám Novákové napsat, že přijdeš v pátek?', 'options' => ['ano', 'ne']], $test->userId, subjectType: 'conversation'));
    Conversations::assistantText($company, $test->userId, 'Novák zaplatil fakturu za koupelnu.');
    Conversations::append(Actor::assistantFor($company->id, $test->userId), $test->userId, 'block', Conversations::block());
    Conversations::append(Actor::system($company->id), $test->userId, 'proposal_ref', [], proposalId: $question);

    return $question;
}

const CHANGE_CODE_SENTENCE = 'Od minula se staly 3 věci, 1 čeká na tebe.';

const CHANGE_TURN_SENTENCE = 'Od rána: Novák zaplatil fakturu za koupelnu. Jedna věc je pro tebe: mám Novákové napsat, že přijdeš v pátek?';

it('když se od Minule něco stalo, řemeslník dostane větu z tahu, která jmenuje lidi a věci', function () {
    threeThingsSinceSeen($this);
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));

    expect(ChangeSentences::prepare($this->company, $this->userId))->toBe(CHANGE_TURN_SENTENCE)
        ->and(sentenceDayPage($this)['changes'])->toBe(['seen_seq' => 1, 'seen_on' => '2026-11-09', 'things' => 3, 'waiting' => 1, 'sentence' => CHANGE_TURN_SENTENCE]);
});

it('tah skládá větu nad seznamem změn: věci se vším, co řemeslník vidí, čekající návrhy a odkdy', function () {
    $question = threeThingsSinceSeen($this);
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));

    ChangeSentences::prepare($this->company, $this->userId);

    [$prompt] = ChangeSentences::prompts($this->model);
    $data = ChangeSentences::data($prompt);
    expect($data)->toMatchArray(['today' => '2026-11-09', 'today_weekday' => 'pondělí', 'seen_at' => '2026-11-09T09:15:00+01:00', 'seen_weekday' => 'pondělí', 'seen_days_ago' => 0, 'changes_total' => 3, 'waiting_total' => 1])
        ->and($data)->not->toHaveKey('now')
        // Odpovědi bez tahu na žádnou jeho zprávu neodpovídají: klíč chybí, data jsou jako před #590.
        ->and(array_values(array_diff(array_keys($data), ['tradesman_name'])))->toBe(['today', 'today_weekday', 'seen_at', 'seen_weekday', 'seen_days_ago', 'changes_total', 'changes', 'waiting_total', 'waiting_by_type', 'waiting'])
        ->and(array_column($data['changes'], 'author'))->toBe(['assistant', 'assistant', 'assistant'])
        ->and($data['changes'][0]['text'])->toBe('Novák zaplatil fakturu za koupelnu.')
        ->and($data['changes'][1]['block'])->toEqual(Conversations::block())
        ->and($data['changes'][2]['proposal'])->toMatchArray(['type' => 'question', 'status' => 'pending', 'payload' => ['kind' => 'text', 'text' => 'Mám Novákové napsat, že přijdeš v pátek?', 'options' => ['ano', 'ne']]])
        ->and($data['waiting'])->toHaveCount(1)
        ->and($data['waiting'][0]['payload']['text'])->toBe('Mám Novákové napsat, že přijdeš v pátek?')
        ->and(Proposals::load(Companies::find($this->company), $question)->status->value)->toBe('pending');
});

it('model dostane i zprávu řemeslníka, na kterou změny odpovídají, i z doby před Minule; změnou ani věcí není', function () {
    $messages = "/api/companies/{$this->company}/conversation/messages";
    $this->withToken($this->token)->putJson("{$messages}/019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e71", ['text' => 'Ahoj.'])->assertOk();
    $this->withToken($this->token)->putJson("{$messages}/019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e72", ['text' => 'Kdy jsem byl u Novákové?'])->assertOk();
    sentenceSeenUpTo($this, 2)->assertOk();
    // Tah vzal jen druhou zprávu (první odpověděl dřív) a odpověď napsal po Minule.
    $turn = app(TurnJournal::class)->start($this->company, AssistantMode::Tradesman, 'conversation', $this->userId, '019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e71', '019a4f6e-8b7a-7c3d-9e2f-1a2b3c4d5e72', 'test');
    Conversations::append(Actor::assistantFor($this->company, $this->userId), $this->userId, 'text_assistant', ['text' => 'U Novákové jsi byl 28. 10.'], turnId: $turn?->id);
    $this->model->push(ChangeSentences::reply('U Novákové jsi byl 28. 10.'));

    ChangeSentences::prepare($this->company, $this->userId);

    $data = ChangeSentences::data(ChangeSentences::prompts($this->model)[0]);
    expect($data['changes_total'])->toBe(1)
        ->and(array_column($data['changes'], 'author'))->toBe(['assistant'])
        ->and(array_column($data['changes'], 'text'))->toBe(['U Novákové jsi byl 28. 10.'])
        ->and($data['tradesman_messages'])->toBe([['source' => 'app', 'received_at' => '2026-11-09T08:15:00+00:00', 'body' => 'Kdy jsem byl u Novákové?']])
        ->and(sentenceDayPage($this)['changes']['things'])->toBe(1);
});

it('model dostane nejvýš 15 posledních věcí a 10 posledních čekajících návrhů, počty jsou celé', function () {
    $company = Companies::find($this->company);
    Conversations::assistantTexts($company, $this->userId, ChangesSinceSeen::LISTED + 2);
    foreach (range(1, ChangesSinceSeen::LISTED_WAITING + 2) as $i) {
        Proposals::question($company, Proposals::room($company, '+4207770001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)));
    }
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));

    ChangeSentences::prepare($this->company, $this->userId);

    $data = ChangeSentences::data(ChangeSentences::prompts($this->model)[0]);
    expect(ChangesSinceSeen::LISTED)->toBe(15)
        ->and($data['changes'])->toHaveCount(15)
        ->and($data['changes_total'])->toBe(17)
        ->and($data['changes'][14]['text'])->toBe('Hotovo 17.')
        ->and($data['waiting'])->toHaveCount(10)
        ->and($data['waiting_total'])->toBe(12);
});

it('model dostane, před kolika dny řemeslník rozhovor viděl: včera 1, dřív víc', function () {
    threeThingsSinceSeen($this);
    $this->travelTo('2026-11-10 07:00:00');
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));
    ChangeSentences::prepare($this->company, $this->userId);
    $this->travelTo('2026-11-13 07:00:00');
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));
    ChangeSentences::prepare($this->company, $this->userId);

    [$yesterday, $earlier] = ChangeSentences::prompts($this->model);
    expect(ChangeSentences::data($yesterday))->toMatchArray(['seen_days_ago' => 1, 'seen_weekday' => 'pondělí', 'today_weekday' => 'úterý'])
        ->and(ChangeSentences::data($earlier))->toMatchArray(['seen_days_ago' => 4, 'seen_weekday' => 'pondělí', 'today_weekday' => 'pátek']);
});

it('počty čekajících podle druhu spočítá kód, i nad rámec seznamu, který model dostane', function () {
    $company = Companies::find($this->company);
    Conversations::assistantText($company, $this->userId);
    foreach (range(1, ChangesSinceSeen::LISTED_WAITING + 1) as $i) {
        Proposals::question($company, Proposals::room($company, '+4207770001'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)));
    }
    Proposals::raise($company, 'notice', ['text' => 'Zákazník potvrdil termín.'], Proposals::room($company));
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));

    ChangeSentences::prepare($this->company, $this->userId);

    $data = ChangeSentences::data(ChangeSentences::prompts($this->model)[0]);
    expect($data['waiting_by_type'])->toBe(['notice' => 1, 'question' => ChangesSinceSeen::LISTED_WAITING + 1])
        ->and($data['waiting_total'])->toBe(ChangesSinceSeen::LISTED_WAITING + 2)
        ->and($data['waiting'])->toHaveCount(ChangesSinceSeen::LISTED_WAITING);
});

it('věta je tah tradesman: jeho systém, instrukce a persona, model z vlastního nastavení, žádné nástroje', function () {
    threeThingsSinceSeen($this);
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));

    ChangeSentences::prepare($this->company, $this->userId);

    [$prompt] = ChangeSentences::prompts($this->model);
    $prefix = implode("\n", array_map(fn ($segment) => $segment->text, $prompt->stablePrefix));
    expect($prompt->tools)->toBe([])
        ->and($prompt->thinking)->toBe(Thinking::Adaptive)
        ->and($prompt->effort?->value)->toBe('low')
        ->and($prompt->outputSchema?->name)->toBe('change_sentence')
        ->and($prefix)->toContain('Jsi parťák řemeslníka')->toContain('Režim řemeslník')->toContain('Parťák: jmenuješ se')->toContain('řemeslník právě otevřel aplikaci');
});

it('model věty jde změnit konfigurací: přemýšlení, úsilí i model, bez nastavení zůstává výchozí', function () {
    threeThingsSinceSeen($this);
    config(['ai.change_sentence.model' => 'claude-sonnet-5-5', 'ai.change_sentence.thinking' => 'adaptive', 'ai.change_sentence.effort' => 'high']);
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));

    ChangeSentences::prepare($this->company, $this->userId);

    [$prompt] = ChangeSentences::prompts($this->model);
    expect($prompt->thinking)->toBe(Thinking::Adaptive)
        ->and($prompt->effort?->value)->toBe('high')
        ->and($prompt->maxTokens)->toBeGreaterThan(1000);
});

it('nastavení věty, které model neumí, odmítne start aplikace', function (array $settings, string $message) {
    config(['ai.driver' => 'anthropic', ...$settings]);

    expect(fn () => app(ChangeSentenceModel::class)->assertSupported())->toThrow(UnsupportedModeSettings::class, $message);
})->with([
    'Sonnet bez přemýšlení' => [['ai.change_sentence.model' => 'claude-sonnet-5-5', 'ai.change_sentence.thinking' => 'off'], 'neumí přemýšlení `off`'],
    'neznámé přemýšlení' => [['ai.change_sentence.thinking' => 'hodně'], 'Neznámé přemýšlení'],
    'neznámé úsilí' => [['ai.change_sentence.effort' => 'hodně'], 'Neznámé úsilí'],
]);

it('hláška při startu radí nastavení věty, ne `AI_MODEL` a `AI_EFFORT` tahu', function (array $settings, string $message) {
    config(['ai.driver' => 'anthropic', ...$settings]);

    try {
        app(ChangeSentenceModel::class)->assertSupported();
        $this->fail('Start měl nastavení odmítnout.');
    } catch (UnsupportedModeSettings $e) {
        expect($e->getMessage())->toContain($message)
            ->toContain('AI_CHANGE_SENTENCE_MODEL')->toContain('AI_CHANGE_SENTENCE_THINKING')->toContain('AI_CHANGE_SENTENCE_EFFORT')
            ->toContain('větou z kódu')
            ->not->toContain('AI_MODEL')->not->toContain('(AI_EFFORT)')->not->toContain('každý tah');
    }
})->with([
    'model neumí' => [['ai.change_sentence.model' => 'claude-sonnet-5-5', 'ai.change_sentence.thinking' => 'off'], 'neumí přemýšlení `off`'],
    'neznámé úsilí' => [['ai.change_sentence.effort' => 'foo'], 'Neznámé úsilí modelu `foo` (AI_CHANGE_SENTENCE_EFFORT).'],
]);

it('platné nastavení věty start aplikace pustí', function () {
    config(['ai.driver' => 'anthropic', 'ai.change_sentence.model' => 'claude-sonnet-5-5', 'ai.change_sentence.thinking' => 'adaptive', 'ai.change_sentence.effort' => 'high']);

    expect(fn () => app(ChangeSentenceModel::class)->assertSupported())->not->toThrow(UnsupportedModeSettings::class);
});

it('věta z tahu ještě není: řemeslník hned dostane větu z kódu a o větu z tahu se požádá na pozadí', function () {
    config(['ai.change_sentence.prepare' => true]);
    Queue::fake();
    threeThingsSinceSeen($this);

    expect(sentenceDayPage($this)['changes']['sentence'])->toBe(CHANGE_CODE_SENTENCE)
        ->and($this->model->prompts())->toBe([]);
    Queue::assertPushed(PrepareChangeSentence::class, fn (PrepareChangeSentence $job) => [$job->companyId, $job->userId, $job->queue, $job->limit] === [$this->company, $this->userId, 'assistant', ChangeSentencePreparation::DAILY_LIMIT]);
});

it('zastaralou větu z tahu neukáže: po nové věci, posunu Minule i druhý den dostane větu z kódu', function (Closure $change, string $sentence) {
    threeThingsSinceSeen($this);
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));
    ChangeSentences::prepare($this->company, $this->userId);

    $change($this);

    expect(sentenceDayPage($this)['changes']['sentence'])->toBe($sentence);
})->with([
    'nová věc' => [fn ($test) => Conversations::assistantText(Companies::find($test->company), $test->userId), 'Od minula se staly 4 věci, 1 čeká na tebe.'],
    'čas Minule při stejném záznamu' => [function ($test) {
        $test->travelTo('2026-11-09 11:00:00');
        sentenceSeenUpTo($test, 1)->assertOk();
    }, CHANGE_CODE_SENTENCE],
    'posun Minule' => [fn ($test) => sentenceSeenUpTo($test, 3)->assertOk(), 'Od minula se stala 1 věc, 1 čeká na tebe.'],
    'jiný čekající návrh' => [fn ($test) => Proposals::question(Companies::find($test->company), Proposals::room(Companies::find($test->company))), 'Od minula se staly 3 věci, 2 čekají na tebe.'],
    'druhý den' => [fn ($test) => $test->travelTo('2026-11-10 07:00:00'), 'Od včera se staly 3 věci, 1 čeká na tebe.'],
]);

it('opakované potvrzení Minule ve stejné hodině větu nezastará a model se nevolá znovu', function () {
    threeThingsSinceSeen($this);
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));
    ChangeSentences::prepare($this->company, $this->userId);

    $this->travelTo('2026-11-09 08:40:00');
    sentenceSeenUpTo($this, 1)->assertOk();

    expect(sentenceDayPage($this)['changes']['sentence'])->toBe(CHANGE_TURN_SENTENCE)
        ->and(ChangeSentences::prepare($this->company, $this->userId))->toBe(CHANGE_TURN_SENTENCE)
        ->and(ChangeSentences::prompts($this->model))->toHaveCount(1);
});

it('otisk hlídá, které návrhy čekají: jiný návrh místo vyřízeného při stejném počtu větu zastará', function () {
    threeThingsSinceSeen($this);
    $company = Companies::find($this->company);
    $answered = Proposals::question($company, Proposals::room($company));
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));
    ChangeSentences::prepare($this->company, $this->userId);
    expect(sentenceDayPage($this)['changes']['sentence'])->toBe(CHANGE_TURN_SENTENCE);

    expect(Proposals::answer($company, $this->userId, $answered, ['option' => 'zítra'])->ok())->toBeTrue();
    Proposals::question($company, Proposals::room($company, '+420777000111'));

    expect(sentenceDayPage($this)['changes'])->toMatchArray(['things' => 3, 'waiting' => 2, 'sentence' => 'Od minula se staly 3 věci, 2 čekají na tebe.']);
});

it('věc, která přibude během volání modelu, větu zastará: uloží se otisk změn, nad kterými vznikla', function () {
    threeThingsSinceSeen($this);
    $this->model->push(function () {
        Conversations::assistantText(Companies::find($this->company), $this->userId, 'Horák poslal fotky.');

        return ChangeSentences::reply(CHANGE_TURN_SENTENCE);
    });

    expect(ChangeSentences::prepare($this->company, $this->userId))->toBe(CHANGE_TURN_SENTENCE)
        ->and(sentenceDayPage($this)['changes']['sentence'])->toBe('Od minula se staly 4 věci, 1 čeká na tebe.');
});

it('když tah selže nebo větu nevrátí, řemeslník dostane větu z kódu a žádná věta se neuloží', function (Closure $reply) {
    threeThingsSinceSeen($this);
    $this->model->push($reply);

    expect(ChangeSentences::prepare($this->company, $this->userId))->toBeNull()
        ->and(sentenceDayPage($this)['changes']['sentence'])->toBe(CHANGE_CODE_SENTENCE)
        ->and(ChangeSentences::kept($this->company, $this->userId))->toBeNull();
})->with([
    'selhání modelu' => [fn () => throw ModelFailed::because('Poskytovatel neodpovídá.')],
    'prázdná věta' => [fn () => ChangeSentences::reply('  ')],
    'odstavec místo věty' => [fn () => ChangeSentences::reply(str_repeat('Novák zaplatil. ', 20))],
]);

it('věta o změnách není věc: nepřibude do rozhovoru, do věcí ani do složeného dne', function () {
    threeThingsSinceSeen($this);
    $before = sentenceDayPage($this);
    $events = count(Conversations::events($this->company));
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));

    ChangeSentences::prepare($this->company, $this->userId);

    $after = sentenceDayPage($this);
    expect($after['changes']['sentence'])->toBe(CHANGE_TURN_SENTENCE)
        ->and($after['changes']['things'])->toBe(3)
        ->and($after['entries'])->toBe($before['entries'])
        ->and($after['previous_day'])->toBe($before['previous_day'])
        ->and(Conversations::visible(Companies::find($this->company), $this->userId))->toBe(4)
        ->and(count(Conversations::events($this->company)))->toBe($events);
});

it('bez věcí od Minule a při úplném startu mluví věta z kódu a model se nevolá', function (Closure $arrange, string $sentence) {
    config(['ai.change_sentence.prepare' => true]);
    Queue::fake();
    $arrange($this);

    expect(ChangeSentences::prepare($this->company, $this->userId))->toBeNull()
        ->and(sentenceDayPage($this)['changes']['sentence'])->toBe($sentence)
        ->and($this->model->prompts())->toBe([]);
    Queue::assertNothingPushed();
})->with([
    'nic nového od Minule' => [function ($test) {
        Conversations::assistantText(Companies::find($test->company), $test->userId);
        sentenceSeenUpTo($test, 1)->assertOk();
    }, 'Od minula nic nového.'],
    'úplný start' => [fn () => null, 'Mám něco udělat?'],
]);

it('denní strop: nad 20 pokusů za den firmy se model nevolá, další den zase ano', function () {
    $company = Companies::find($this->company);
    for ($i = 1; $i <= ChangeSentencePreparation::DAILY_LIMIT; $i++) {
        Conversations::assistantText($company, $this->userId, "Hotovo {$i}.");
        $this->model->push(ChangeSentences::reply("Věta {$i}."));
        expect(ChangeSentences::prepare($this->company, $this->userId))->toBe("Věta {$i}.");
    }
    Conversations::assistantText($company, $this->userId);

    expect(ChangeSentences::prepare($this->company, $this->userId))->toBeNull()
        ->and(ChangeSentences::prompts($this->model))->toHaveCount(ChangeSentencePreparation::DAILY_LIMIT);

    $this->travelTo('2026-11-10 07:00:00');
    Conversations::assistantText($company, $this->userId);
    $this->model->push(ChangeSentences::reply('Od včera: hotovo.'));
    expect(ChangeSentences::prepare($this->company, $this->userId))->toBe('Od včera: hotovo.');
    Conversations::assistantText($company, $this->userId);
    $this->model->push(ChangeSentences::reply('Dnes: hotovo dvakrát.'));
    expect(ChangeSentences::prepare($this->company, $this->userId))->toBe('Dnes: hotovo dvakrát.');
});

it('do denního stropu se počítá každý pokus: selhání ani nepoužitelná odpověď strop neobejdou', function () {
    $company = Companies::find($this->company);
    for ($i = 1; $i <= ChangeSentencePreparation::DAILY_LIMIT; $i++) {
        Conversations::assistantText($company, $this->userId, "Hotovo {$i}.");
        $this->model->push($i % 2 === 0 ? fn () => throw ModelFailed::because('Poskytovatel neodpovídá.') : ChangeSentences::reply(str_repeat('Novák zaplatil. ', 20)));
        expect(ChangeSentences::prepare($this->company, $this->userId))->toBeNull();
    }
    Conversations::assistantText($company, $this->userId);

    expect(ChangeSentences::prepare($this->company, $this->userId))->toBeNull()
        ->and(ChangeSentences::prompts($this->model))->toHaveCount(ChangeSentencePreparation::DAILY_LIMIT);
});

it('příprava po nové věci nechá posledních 5 pokusů na otevření aplikace', function () {
    $company = Companies::find($this->company);
    $background = new PrepareChangeSentence($this->company, $this->userId, ChangeSentencePreparation::BACKGROUND_LIMIT);
    $preparation = app(ChangeSentencePreparation::class);
    for ($i = 1; $i <= ChangeSentencePreparation::BACKGROUND_LIMIT; $i++) {
        Conversations::assistantText($company, $this->userId, "Hotovo {$i}.");
        $this->model->push(ChangeSentences::reply("Věta {$i}."));
        $background->handle($preparation);
    }
    Conversations::assistantText($company, $this->userId);

    $background->handle($preparation);
    expect(ChangeSentencePreparation::BACKGROUND_LIMIT)->toBe(15)
        ->and(ChangeSentences::prompts($this->model))->toHaveCount(15);

    $this->model->push(ChangeSentences::reply('Věta při otevření.'));
    (new PrepareChangeSentence($this->company, $this->userId))->handle($preparation);
    expect(ChangeSentences::prompts($this->model))->toHaveCount(16)
        ->and(ChangeSentences::kept($this->company, $this->userId))->toBe('Věta při otevření.');
});

it('pro tytéž změny se věta skládá jednou', function () {
    threeThingsSinceSeen($this);
    $this->model->push(ChangeSentences::reply(CHANGE_TURN_SENTENCE));

    ChangeSentences::prepare($this->company, $this->userId);

    expect(ChangeSentences::prepare($this->company, $this->userId))->toBe(CHANGE_TURN_SENTENCE)
        ->and(ChangeSentences::prompts($this->model))->toHaveCount(1);
});

it('o přípravu jednoho rozhovoru čeká ve frontě nejvýš jeden job; vypnutá příprava nepošle nic', function () {
    Queue::fake();
    PrepareChangeSentence::request($this->company, $this->userId);
    Queue::assertNothingPushed();

    config(['ai.change_sentence.prepare' => true]);
    PrepareChangeSentence::request($this->company, $this->userId);
    PrepareChangeSentence::request($this->company, $this->userId, 60);

    Queue::assertPushed(PrepareChangeSentence::class, 1);
});
