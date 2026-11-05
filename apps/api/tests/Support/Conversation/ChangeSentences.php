<?php

namespace Tests\Support\Conversation;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentencePreparation;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceWriter;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;

/**
 * Harness pro větu o změnách z tahu `tradesman` (#461): příprava tak, jak ji pouští job na pozadí,
 * odpověď modelu s větou a čtení připravených vět pod RLS firmy i uživatele.
 */
final class ChangeSentences
{
    /** Odpověď modelu s větou podle schématu `change_sentence`. */
    public static function reply(string $sentence): Reply
    {
        return Reply::withText(json_encode(['sentence' => $sentence], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Připraví větu pro rozhovor uživatele, jako to udělá job na pozadí. */
    public static function prepare(string $companyId, string $userId): ?string
    {
        return app(ChangeSentencePreparation::class)->prepare($companyId, $userId);
    }

    /**
     * Volání modelu, která skládala větu o změnách.
     *
     * @return list<Prompt>
     */
    public static function prompts(FakeModel $model): array
    {
        return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ChangeSentenceWriter::PURPOSE));
    }

    /**
     * Data o změnách, která model dostal v první zprávě.
     *
     * @return array<string, mixed>
     */
    public static function data(Prompt $prompt): array
    {
        $block = $prompt->messages[0]->content[0] ?? null;
        $text = $block instanceof Text ? $block->text : '';

        return json_decode(substr($text, (int) strpos($text, '{')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** Uložená věta rozhovoru uživatele `$userId`, nebo `null`, když zatím žádná nevznikla. */
    public static function kept(string $companyId, string $userId): ?string
    {
        return UserContext::run($userId, fn () => CompanyContext::run($companyId, fn () => DB::table('conversation_change_sentences')->value('sentence')));
    }

    /** Kolik řádků vět vidí uživatel `$viewer` ve firmě `$companyId` (RLS firmy i uživatele). */
    public static function visible(string $companyId, string $viewer): int
    {
        return UserContext::run($viewer, fn () => CompanyContext::run($companyId, fn () => DB::table('conversation_change_sentences')->count()));
    }
}
