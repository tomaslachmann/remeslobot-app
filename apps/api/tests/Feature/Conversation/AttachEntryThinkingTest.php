<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Conversation\Actions\AttachEntryThinking;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\Block\BlockKind;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Doplnění přemýšlení k zapsanému záznamu (#760): jen v rozhovoru vlastníka a jen v jeho firmě,
 * cizí záznam je 404 (ADR 0038); co přemýšlení nese, říká modul druhu.
 */

function blockEntry(Company $company, string $userId): string
{
    return Conversations::append(Actor::assistantFor($company->id, $userId), $userId, BlockKind::NAME, Conversations::block())->data['entry_id'];
}

function attachThinking(Company $company, string $userId, string $entryId, ?Actor $actor = null, ?EntryThinking $thinking = null): Result
{
    return UserContext::run($userId, fn () => app(Conversation::class)->attachThinking(
        $actor ?? Actor::assistantFor($company->id, $userId),
        new AttachEntryThinking($entryId, $thinking ?? new EntryThinking('Mrknu.', 1200)),
    ));
}

function storedBody(Company $company, string $userId, string $entryId): array
{
    return UserContext::run($userId, fn () => CompanyContext::run($company->id, fn () => ConversationEntry::query()->findOrFail($entryId)->body));
}

it('doplní přemýšlení k bloku vlastníka a obsah bloku nechá', function () {
    [$company] = Companies::two();
    $user = Proposals::tradesman($company);
    $entry = blockEntry($company, $user);

    expect(attachThinking($company, $user, $entry)->ok())->toBeTrue()
        ->and(storedBody($company, $user, $entry))->toEqual([...Conversations::block(), 'thinking' => ['text' => 'Mrknu.', 'duration_ms' => 1200]]);
});

it('stejné přemýšlení podruhé nic nezmění, jiné přemýšlení u téhož záznamu odmítne', function () {
    [$company] = Companies::two();
    $user = Proposals::tradesman($company);
    $entry = blockEntry($company, $user);
    attachThinking($company, $user, $entry);

    expect(attachThinking($company, $user, $entry)->replayed)->toBeTrue()
        ->and(fn () => attachThinking($company, $user, $entry, thinking: new EntryThinking('Jiné.', 5)))->toThrow(Rejection::class)
        ->and(storedBody($company, $user, $entry)['thinking']['text'])->toBe('Mrknu.');
});

it('záznam jiné firmy je 404 a zůstane beze změny', function () {
    [$a, $b] = Companies::two();
    $userA = Proposals::tradesman($a);
    $userB = Proposals::tradesman($b);
    $entry = blockEntry($b, $userB);

    expect(fn () => attachThinking($a, $userA, $entry))->toThrow(ModelNotFoundException::class)
        ->and(storedBody($b, $userB, $entry))->toEqual(Conversations::block());
});

it('záznam kolegy ve stejné firmě je 404 a zůstane beze změny', function () {
    [$company] = Companies::two();
    $user = Proposals::tradesman($company);
    $colleague = Proposals::tradesman($company);
    $entry = blockEntry($company, $user);

    expect(fn () => attachThinking($company, $colleague, $entry))->toThrow(ModelNotFoundException::class)
        ->and(storedBody($company, $user, $entry))->toEqual(Conversations::block());
});

it('ID, které není UUID nebo neexistuje, je 404', function (string $id) {
    [$company] = Companies::two();
    $user = Proposals::tradesman($company);

    expect(fn () => attachThinking($company, $user, $id))->toThrow(ModelNotFoundException::class);
})->with(['ne UUID' => 'x', 'neexistuje' => fn () => (string) Str::uuid7()]);

it('přemýšlení k záznamu, který ho nenese, odmítne', function () {
    [$company] = Companies::two();
    $user = Proposals::tradesman($company);
    $entry = Conversations::append(Actor::tradesman($company->id, $user), $user, 'text_user', ['text' => 'Kdy mám volno?'])->data['entry_id'];

    expect(attachThinking($company, $user, $entry, Actor::tradesman($company->id, $user))->ok())->toBeFalse()
        ->and(storedBody($company, $user, $entry))->toBe(['text' => 'Kdy mám volno?']);
});

it('blok s přemýšlením i bez něj je platný, neplatné přemýšlení odmítne', function () {
    $kind = app(BlockKind::class);

    expect(fn () => $kind->validate(new EntryContent(Conversations::block())))->not->toThrow(Rejection::class)
        ->and(fn () => $kind->validate(new EntryContent([...Conversations::block(), 'thinking' => ['text' => 'Mrknu.', 'duration_ms' => 1]])))->not->toThrow(Rejection::class)
        ->and(fn () => $kind->validate(new EntryContent([...Conversations::block(), 'thinking' => ['text' => '', 'duration_ms' => 1]])))->toThrow(Rejection::class)
        ->and(fn () => $kind->validate(new EntryContent([...Conversations::block(), 'thinking' => ['text' => 'Mrknu.']])))->toThrow(Rejection::class);
});
