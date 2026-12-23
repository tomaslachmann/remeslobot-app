<?php

namespace App\Domain\Conversation;

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Conversation\Actions\AppendEntry;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Tentýž záznam od systému do rozhovoru každého aktivního člena firmy z kontextu, nejvýš jednou na klíč a člena:
 * ID záznamu je z nich odvozené. Odmítnutí u jednoho člena ostatní nezastaví a zapíše se do logu.
 */
final readonly class MemberEntries
{
    public function __construct(private Conversation $conversation) {}

    /**
     * @param  Closure(string): array<string, mixed>  $body  obsah záznamu pro uživatele
     * @param  array<string, string>  $context  co záznam nese, pro log
     * @return bool jestli záznam má aspoň jeden člen (i z dřívějška)
     */
    public function append(string $key, string $kind, Closure $body, array $context): bool
    {
        $actor = Actor::system(Company::current()->id);
        $reached = false;
        foreach (Membership::activeUserIds() as $userId) {
            $refusal = $this->conversation->refusalOf($actor, new AppendEntry(EntryIds::derived("{$key}:{$userId}"), $userId, $kind, $body($userId)));
            // Záznam už člen má, jen se mezitím změnil jeho text (třeba oslovení).
            if ($refusal === null || $refusal->reasonCode === 'entry_id_taken') {
                $reached = true;
            } else {
                Log::warning('Záznam nejde připsat do rozhovoru.', [...$context, 'user_id' => $userId, 'reason' => $refusal->getMessage()]);
            }
        }

        return $reached;
    }
}
