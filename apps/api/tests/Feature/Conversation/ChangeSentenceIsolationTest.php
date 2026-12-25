<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\FakeModel;
use App\Domain\Conversation\Actions\KeepChangeSentence;
use App\Domain\Conversation\Actions\ReserveChangeSentence;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Conversation\ChangeSentences;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Oddělení vět o změnách (#461, definice hotovo, ADR 0038): věta z tahu patří jen vlastníkovi
 * rozhovoru v jeho firmě. Kolega ani jiná firma ji nevidí, databáze řádek cizího uživatele
 * odmítne sama a ukládá ji jen systém (příprava na pozadí).
 */

/** Vloží větu mimo modul, jen přes `Actions::run` (příznak akce): zkouší samotnou databázi. */
function rawSentence(string $companyId, string $userId, string $contextUserId): void
{
    $insert = new class($userId) implements Action, Free
    {
        public function __construct(public string $userId) {}

        public function handle(ActionContext $context): array
        {
            DB::table('conversation_change_sentences')->insert([
                'id' => (string) Str::uuid7(), 'company_id' => $context->companyId(), 'user_id' => $this->userId, 'fingerprint' => str_repeat('a', 64),
                'sentence' => 'Od rána: Novák zaplatil.', 'prepared_at' => now(), 'attempted_on' => '2026-11-09', 'attempts' => 1,
            ]);

            return [];
        }
    };
    UserContext::run($contextUserId, fn () => app(Actions::class)->run(Actor::system($companyId), $insert));
}

it('věta z tahu je jen vlastníka rozhovoru: kolega ani jiná firma ji nevidí', function () {
    [$company, $other] = Companies::two();
    $me = Proposals::tradesman($company);
    $colleague = Proposals::tradesman($company);
    Conversations::assistantText($company, $me, 'Novák zaplatil.');
    FakeModel::swap([ChangeSentences::reply('Od rána: Novák zaplatil.')]);

    expect(ChangeSentences::prepare($company->id, $me))->toBe('Od rána: Novák zaplatil.')
        ->and(ChangeSentences::visible($company->id, $me))->toBe(1)
        ->and(ChangeSentences::visible($company->id, $colleague))->toBe(0)
        ->and(ChangeSentences::visible($other->id, $me))->toBe(0);
});

it('větu pro rozhovor uživatele z jiné firmy příprava nesloží a model nevolá', function () {
    [$company, $other] = Companies::two();
    $outsider = Proposals::tradesman($other);
    Conversations::assistantText($other, $outsider);
    $model = FakeModel::swap();

    expect(ChangeSentences::prepare($company->id, $outsider))->toBeNull()
        ->and($model->prompts())->toBe([]);
});

it('rozhovor člena, kterému skončilo aktivní členství, větu z tahu nedostane a model se nevolá', function () {
    [$company] = Companies::two();
    $member = Proposals::tradesman($company);
    Conversations::assistantText($company, $member, 'Novák zaplatil.');
    app(Actions::class)->run(Actor::system($company->id), new class($member) implements Action, Free
    {
        public function __construct(public string $userId) {}

        public function handle(ActionContext $context): array
        {
            DB::table('memberships')->where('user_id', $this->userId)->update(['state' => 'pending']);

            return [];
        }
    });
    $model = FakeModel::swap();

    expect(ChangeSentences::prepare($company->id, $member))->toBeNull()
        ->and($model->prompts())->toBe([]);
});

it('databáze sama odmítne větu cizího uživatele i bez kontroly v kódu', function () {
    [$company, $other] = Companies::two();
    $me = Proposals::tradesman($company);
    $colleague = Proposals::tradesman($company);
    $outsider = Proposals::tradesman($other);

    expect(fn () => rawSentence($company->id, $colleague, $me))->toThrow(QueryException::class, 'row-level security')
        ->and(fn () => rawSentence($company->id, $outsider, $outsider))->toThrow(QueryException::class, 'foreign key')
        ->and(fn () => rawSentence($company->id, $me, $me))->not->toThrow(QueryException::class)
        ->and(ChangeSentences::visible($company->id, $colleague))->toBe(0);
});

it('pokus rezervuje a větu ukládá jen systém, ne řemeslník ani parťák', function (string $actor, Closure $action) {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);
    $actors = ['řemeslník' => Actor::tradesman($company->id, $me), 'parťák' => Actor::assistantFor($company->id, $me)];

    $result = UserContext::run($me, fn () => app(Actions::class)->run($actors[$actor], $action($me)));

    expect($result->data['code'] ?? null)->toBe('not_system')
        ->and(ChangeSentences::visible($company->id, $me))->toBe(0);
})->with(['řemeslník', 'parťák'])->with([
    'uložení věty' => [fn (string $me) => new KeepChangeSentence($me, str_repeat('a', 64), 'Od rána: nic.', erasuresBefore: 0)],
    'rezervace pokusu' => [fn (string $me) => new ReserveChangeSentence($me, '2026-11-09', 20)],
]);

it('větu nelze uložit bez zarezervovaného pokusu', function () {
    [$company] = Companies::two();
    $me = Proposals::tradesman($company);

    $result = UserContext::run($me, fn () => app(Actions::class)->run(Actor::system($company->id), new KeepChangeSentence($me, str_repeat('a', 64), 'Od rána: nic.', erasuresBefore: 0)));

    expect($result->data['code'] ?? null)->toBe('not_reserved')
        ->and(ChangeSentences::visible($company->id, $me))->toBe(0);
});
