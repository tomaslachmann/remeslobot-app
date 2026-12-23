<?php

namespace Tests\Support\Conversation;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ConversationSummaryComposer;
use App\Domain\Conversation\Actions\KeepConversationSummary;
use App\Domain\Conversation\Summaries\ConversationSummary;
use App\Domain\People\ErasureLedger\ErasureLedger;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;

/**
 * Harness pro shrnutí rozhovoru (#807): složení tak, jak ho pouští job na pozadí, odpověď modelu,
 * uložení hotového shrnutí a čtení pod RLS firmy i uživatele.
 */
final class ConversationSummaries
{
    /** Odpověď modelu se shrnutím podle schématu `conversation_summary`. */
    public static function reply(string $summary): Reply
    {
        return Reply::withText(json_encode(['summary' => $summary], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Složí shrnutí rozhovoru uživatele, jako to udělá job na pozadí. */
    public static function compose(string $companyId, string $userId): void
    {
        app(ConversationSummaryComposer::class)->compose($companyId, $userId);
    }

    /** Uloží hotové shrnutí záznamů `$fromSeq` až `$toSeq` jako systém. */
    public static function keep(string $companyId, string $userId, int $fromSeq, int $toSeq, string $text = 'Řešili jste dlažbu.', ?int $previousToSeq = null): Result
    {
        return UserContext::run($userId, fn () => app(Actions::class)->run(Actor::system($companyId), new KeepConversationSummary($userId, $fromSeq, $toSeq, $text, null, $previousToSeq, CompanyContext::run($companyId, ErasureLedger::count(...)))));
    }

    /** Uložené shrnutí rozhovoru uživatele, nebo `null`. */
    public static function kept(string $companyId, string $userId): ?ConversationSummary
    {
        return UserContext::run($userId, fn () => CompanyContext::run($companyId, fn () => ConversationSummary::current()));
    }

    /** Kolik shrnutí vidí uživatel `$viewer` ve firmě `$companyId` (RLS firmy i uživatele). */
    public static function visible(string $companyId, string $viewer): int
    {
        return UserContext::run($viewer, fn () => CompanyContext::run($companyId, fn () => DB::table('conversation_summaries')->count()));
    }

    /**
     * Volání modelu, která skládala shrnutí.
     *
     * @return list<Prompt>
     */
    public static function prompts(FakeModel $model): array
    {
        return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ConversationSummaryComposer::PURPOSE));
    }

    /**
     * Data, která model dostal v první zprávě.
     *
     * @return array{previous_summary: array<string, mixed>|null, entries: list<array<string, mixed>>, omitted_steps?: int}
     */
    public static function data(Prompt $prompt): array
    {
        $block = $prompt->messages[0]->content[0] ?? null;
        $text = $block instanceof Text ? $block->text : '';

        return json_decode(substr($text, (int) strpos($text, '{')), true, flags: JSON_THROW_ON_ERROR);
    }
}
