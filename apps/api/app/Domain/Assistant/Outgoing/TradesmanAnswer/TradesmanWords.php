<?php

namespace App\Domain\Assistant\Outgoing\TradesmanAnswer;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FollowUp\UnsentMessages;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\Conversation\SeenCards;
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
 * Karty, o kterých tah ví (okno historie, vstupy, čekající karty a karty, které nahradily, {@see SeenCards}), jeho slova
 * nejsou: kontrola je dostane zvlášť (`cards`, živé ověření 18. 12. 2026 B1), ve stejném rozsahu v každém tahu, ne jen
 * v tahu s výsledkem karty. Co nová karta nahradila (`outcome.replaces` u výsledku karty ve vstupu) je v `cards` jako
 * karta s `replaced_by`, proto z obalu vstupu vypadne (review #2125 S1); stejně fakta znění (`outcome.facts`), která
 * `cards` nesou u karty. Bez karet klíč chybí.
 *
 * Znění zprávy, která z karty neodešla (`outcome.message` se stavem {@see UnsentMessages::NOT_SENT}, #1819), napsala Bára
 * a řemeslník ho nepřijal: z obalu vypadne, i s větou karty, která z něj může citovat ({@see self::withoutUnsent()}).
 */
final readonly class TradesmanWords
{
    public const string CARDS = 'cards';

    /** Co výsledek karty ve vstupu nese a kontrola má v `cards`: předchůdce a fakta znění (#1717 B1'). */
    private const array IN_CARDS = ['replaces' => true, 'facts' => true];

    public function __construct(private ConversationTurnSubject $conversation) {}

    /**
     * @return array{tradesman_said: list<array<string, mixed>>, cards?: list<array<string, mixed>>, tradesman_earlier: list<array{text: string, at: string}>}
     */
    public function of(AssistantTurn $turn, TurnInputs $inputs): array
    {
        return CompanyContext::run($turn->companyId, function () use ($turn, $inputs): array {
            $said = [];
            foreach (array_map(self::withoutUnsent(...), $inputs->envelopes()) as $envelope) {
                $outcome = $envelope['outcome'] ?? null;
                if (is_array($outcome) && array_intersect_key($outcome, self::IN_CARDS) !== []) {
                    $envelope = [...$envelope, 'outcome' => array_diff_key($outcome, self::IN_CARDS)];
                }
                $said[] = $envelope;
            }
            $seen = $this->conversation->seenInHistory($turn, $inputs);

            return [
                'tradesman_said' => $said,
                ...($seen['cards'] === [] ? [] : [self::CARDS => $seen['cards']]),
                'tradesman_earlier' => $seen['tradesman_earlier'],
            ];
        });
    }

    /**
     * Obal výsledku karty bez znění zprávy, která neodešla: zůstane její stav. Větu karty nese obal pod `in_reply_to.question`
     * a karta s nálezem kontroly v ní cituje místa zprávy; větu složenou z dat má kontrola v `cards`. Co schválil a neprošlo,
     * má dál v `in_reply_to.approved_message`.
     *
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>
     */
    private static function withoutUnsent(array $envelope): array
    {
        $outcome = $envelope['outcome'] ?? null;
        $message = is_array($outcome) ? $outcome['message'] ?? null : null;
        if (! is_array($outcome) || ! is_array($message) || ($message['status'] ?? null) !== UnsentMessages::NOT_SENT) {
            return $envelope;
        }
        $replied = $envelope['in_reply_to'] ?? null;

        return [
            ...$envelope,
            'outcome' => [...$outcome, 'message' => ['status' => UnsentMessages::NOT_SENT]],
            ...(is_array($replied) ? ['in_reply_to' => array_diff_key($replied, ['question' => true])] : []),
        ];
    }
}
