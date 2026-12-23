<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ConversationSummaryComposer;
use App\Domain\Conversation\Actions\KeepConversationSummary;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Conversation\ConversationSummaries;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Oddělení shrnutí rozhovoru (#807, definice hotovo, ADR 0038): shrnutí patří jen vlastníkovi
 * rozhovoru v jeho firmě. Kolega ani jiná firma ho nevidí, databáze řádek cizího uživatele
 * odmítne sama a ukládá ho jen systém.
 */

function rawSummary(string $companyId, string $userId, string $contextUserId): void
{
    $insert = new class($userId) implements Action, Free
    {
        public function __construct(public string $userId) {}

        public function handle(ActionContext $context): array
        {
            DB::table('conversation_summaries')->insert([
                'id' => (string) Str::uuid7(), 'company_id' => $context->companyId(), 'user_id' => $this->userId,
                'from_seq' => 1, 'to_seq' => 20, 'text' => 'Řešili jste dlažbu.', 'composed_at' => now(),
            ]);

            return [];
        }
    };
    UserContext::run($contextUserId, fn () => app(Actions::class)->run(Actor::system($companyId), $insert));
}

it('shrnutí je jen vlastníka rozhovoru: kolega ani jiná firma ho nevidí', function () {
    [$company, $other] = Companies::two();
    $me = Proposals::tradesman($company);
    $colleague = Proposals::tradesman($company);
    Conversations::assistantTexts($company, $me, ConversationSummaryComposer::THRESHOLD);
    FakeModel::swap([ConversationSummaries::reply('Řešili jste dlažbu.')]);

    ConversationSummaries::compose($company->id, $me);

    expect(ConversationSummaries::visible($company->id, $me))->toBe(1)
        ->and(ConversationSummaries::visible($company->id, $colleague))->toBe(0)
        ->and(ConversationSummaries::visible($other->id, $me))->toBe(0);
});

it('do shrnutí jdou jen záznamy vlastníka rozhovoru, ne kolegy', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $colleague = Proposals::tradesman($company);
    Conversations::assistantTexts($company, $me, ConversationSummaryComposer::THRESHOLD);
    Conversations::assistantText($company, $colleague, 'Tajná věc kolegy.');
    $model = FakeModel::swap([ConversationSummaries::reply('Řešili jste dlažbu.')]);

    ConversationSummaries::compose($company->id, $me);

    expect(json_encode(ConversationSummaries::data($model->prompts()[0]), JSON_UNESCAPED_UNICODE))->not->toContain('Tajná věc kolegy.');
});

it('shrnutí pro uživatele z jiné firmy se nesloží a model se nevolá', function () {
    [$company, $other] = Companies::two();
    $outsider = Proposals::tradesman($other);
    Conversations::assistantTexts($other, $outsider, ConversationSummaryComposer::THRESHOLD);
    $model = FakeModel::swap();

    ConversationSummaries::compose($company->id, $outsider);

    expect($model->prompts())->toBe([])
        ->and(ConversationSummaries::visible($other->id, $outsider))->toBe(0);
});

it('databáze sama odmítne shrnutí cizího uživatele i bez kontroly v kódu', function () {
    [$company, $other] = Companies::two();
    $me = Proposals::tradesman($company);
    $colleague = Proposals::tradesman($company);
    $outsider = Proposals::tradesman($other);

    expect(fn () => rawSummary($company->id, $colleague, $me))->toThrow(QueryException::class, 'row-level security')
        ->and(fn () => rawSummary($company->id, $outsider, $outsider))->toThrow(QueryException::class, 'foreign key')
        ->and(fn () => rawSummary($company->id, $me, $me))->not->toThrow(QueryException::class)
        ->and(ConversationSummaries::visible($company->id, $colleague))->toBe(0);
});

it('shrnutí ukládá jen systém, ne řemeslník ani parťák', function (string $actor) {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $actors = ['řemeslník' => Actor::tradesman($company->id, $me), 'parťák' => Actor::assistantFor($company->id, $me)];

    $result = UserContext::run($me, fn () => app(Actions::class)->run($actors[$actor], new KeepConversationSummary($me, 1, 20, 'Řešili jste dlažbu.', null, null, 0)));

    expect($result->data['code'] ?? null)->toBe('not_system')
        ->and(ConversationSummaries::visible($company->id, $me))->toBe(0);
})->with(['řemeslník', 'parťák']);

it('zastaralé shrnutí nepřepíše novější: pozdní nebo opakovaný běh se odmítne', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    ConversationSummaries::keep($company->id, $me, 1, 20, 'Novější paměť.');

    $late = ConversationSummaries::keep($company->id, $me, 1, 15, 'Starší běh, který doběhl pozdě.');
    $first = ConversationSummaries::keep($company->id, $me, 1, 30, 'Běh, který předchozí shrnutí neviděl.');

    expect($late->data['code'] ?? null)->toBe('summary_moved')
        ->and($first->data['code'] ?? null)->toBe('summary_moved')
        ->and(ConversationSummaries::kept($company->id, $me)?->text)->toBe('Novější paměť.');
});

it('když shrnutí mezitím zmizelo (výmaz), starší běh ho znovu nezaloží', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);

    $late = ConversationSummaries::keep($company->id, $me, 1, 30, 'Běh z doby před výmazem.', 20);

    expect($late->data['code'] ?? null)->toBe('summary_moved')
        ->and(ConversationSummaries::kept($company->id, $me))->toBeNull();
});
