<?php

namespace App\Domain\Assistant\Outgoing\TradesmanAnswer;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\Conversation\ReplacedCards;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Support\Tenancy\CompanyContext;

/**
 * Co řemeslník řekl v rozhovoru, který tah dostal (#1717): částku z jeho slov smí Bára zopakovat. Jeho zprávy v tomto
 * tahu (`tradesman_said`, obaly vstupů) i dřív v historii (`tradesman_earlier`, jen jeho text a čas); kroky Báry,
 * shrnutí ani znění karet ne. Skládá se až pro kontrolu ({@see TradesmanAnswerChannel::evidence()}).
 *
 * Obal vstupu tohoto tahu nese i `in_reply_to` se zněním karty záměrně: když řemeslník právě odpověděl „Jo“ na kartu
 * s částkou, je její znění to, co schválil, a Bára ho smí říct (rozhodnutí orchestrátora 3. 12. 2026).
 *
 * Co nová karta nahradila (`outcome.replaces` u výsledku karty ve vstupu, {@see ReplacedCards}) jeho slova nejsou: je
 * to znění, které platilo dřív. Kontrola ho dostane zvlášť (`replaced_cards`, review #2125 S1), ať starou částku nebere
 * jako tu, kterou řemeslník řekl; bez nahrazené karty klíč chybí.
 */
final readonly class TradesmanWords
{
    public const string REPLACED = 'replaced_cards';

    public function __construct(private ConversationTurnSubject $conversation) {}

    /**
     * @return array{tradesman_said: list<array<string, mixed>>, replaced_cards?: list<array<string, mixed>>, tradesman_earlier: list<array{text: string, at: string}>}
     */
    public function of(AssistantTurn $turn, TurnInputs $inputs): array
    {
        return CompanyContext::run($turn->companyId, function () use ($turn, $inputs): array {
            $said = [];
            $replaced = [];
            foreach ($inputs->envelopes() as $envelope) {
                $outcome = $envelope['outcome'] ?? null;
                if (is_array($outcome) && is_array($outcome['replaces'] ?? null)) {
                    /** @var array<string, mixed> $replaces data výsledku karty ({@see ReplacedCards}) */
                    $replaces = $outcome['replaces'];
                    $replaced[] = $replaces;
                    unset($outcome['replaces']);
                    $envelope = [...$envelope, 'outcome' => $outcome];
                }
                $said[] = $envelope;
            }

            return [
                'tradesman_said' => $said,
                ...($replaced === [] ? [] : [self::REPLACED => $replaced]),
                'tradesman_earlier' => $this->conversation->tradesmanHistory($turn, $inputs),
            ];
        });
    }
}
