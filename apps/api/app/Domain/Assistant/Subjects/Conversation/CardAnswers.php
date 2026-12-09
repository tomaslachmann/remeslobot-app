<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\SystemInput;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\FailureFactsType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;

/**
 * Odpovědi na karty u záznamů rozhovoru jako data pro model: na co se Bára ptala a kdy, fakta o neprovedení, jestli text
 * zapsal kód za řemeslníka, a výsledek karty od systému jako vstup tahu (#1820). Sdílí ho výtah historie
 * ({@see EntryDigest}). Co je znění a fakta, říká modul návrhu; tady se podle druhu nevětví.
 *
 * @phpstan-import-type AnswerContext from TurnInput
 */
final readonly class CardAnswers
{
    public function __construct(private EntryKinds $kinds, private ProposalTypes $types, private CardOutcomes $outcomes, private FailedSteps $failedSteps, private CardConversation $cards) {}

    /**
     * Odpovědi na návrhy u vstupů tahu podle ID záznamu: na co se Bára ptala a kdy, případně fakta o neprovedení, a jestli text
     * zapsal kód za něj (`written_for_him`, #1823). Vstupem je i výsledek karty od systému ({@see SystemInput}, #1820); u karty,
     * kterou na kartě vyřídil on sám, nese jeho odpověď (`said_on_card`, {@see self::saidOnCard()}).
     * Čas je v pásmu firmy, aby si Bára „středu“ z pondělní otázky ve čtvrtek nevyložila jako příští.
     * Co je znění a fakta, říká modul návrhu. Čte ve firmě z kontextu volajícího.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, array{in_reply_to: AnswerContext|null, from: string|null, written_for_him: bool, said_on_card: string|null}>
     */
    public function answers(array $entries): array
    {
        return $this->of($entries, $this->referenced($entries));
    }

    /**
     * Výtah vyřízené karty jako v historii ({@see CardOutcomes}) u vstupu, který je výsledkem karty od systému ({@see SystemInput},
     * #1820, #1828): jak odpověděl a kudy (`answer`, `answered_via`) a jak to dopadlo. Odpověď nese i fakta výsledku, která
     * dřív nesla věta za něj (číslo dokladu, co neodešlo). Bez znění, to nese `in_reply_to` vstupu ({@see self::answers()}),
     * a bez zprávy zákazníka: obal vstupu je opora částek (#1717).
     *
     * @param  list<ConversationEntry>  $entries  vstupy tahu
     * @return array<string, array<string, mixed>> podle ID záznamu; záznam bez vyřízené karty chybí
     */
    public function systemOutcomes(array $entries): array
    {
        $system = array_filter($entries, fn (ConversationEntry $entry) => $this->kinds->stored($entry->kind) instanceof SystemInput);
        $proposals = $this->referenced(array_values($system));
        $outcomes = $proposals === [] ? [] : $this->outcomes->of($proposals);

        return collect($system)->mapWithKeys(fn (ConversationEntry $entry) => [$entry->id => array_diff_key($outcomes[$entry->proposal_id ?? ''] ?? [], ['text' => true, 'customer_message' => true])])->filter()->all();
    }

    /**
     * Odpovědi na návrhy u záznamů `$entries` (vstupy tahu, nebo zprávy řemeslníka v historii, {@see EntryDigest::briefs()}).
     *
     * @param  array<int, ConversationEntry>  $entries
     * @param  array<string, Proposal>  $proposals  návrhy, na které záznamy odkazují
     * @return array<string, array{in_reply_to: AnswerContext|null, from: string|null, written_for_him: bool, said_on_card: string|null}>
     */
    public function of(array $entries, array $proposals): array
    {
        if ($proposals === []) {
            return [];
        }
        $timezone = Company::current()->timezone->name;
        $answers = [];
        $failed = [];
        $systemFailed = [];
        $groups = [];
        foreach ($entries as $entry) {
            $proposal = $proposals[$entry->proposal_id ?? ''] ?? null;
            if ($proposal === null) {
                continue;
            }
            // Druh karty, který registr už nezná (stará karta v historii), odpověď nemá; za jeho slova se text nebere ani tak.
            $type = $this->types->find($proposal->type);
            if ($type === null) {
                $answers[$entry->id] = ['in_reply_to' => null, 'from' => null, 'written_for_him' => $this->writtenForHim($entry, $proposal), 'said_on_card' => null];

                continue;
            }
            $question = $type instanceof SpokenAnswerType ? $type->spokenQuestion($proposal) : null;
            $isFailure = $proposal->outcome === SettlementOutcome::Failed;
            $answers[$entry->id] = [
                'in_reply_to' => $question === null ? null : ['question' => $question, 'asked_at' => self::raisedAt($proposal, $timezone)],
                'from' => $isFailure ? TurnInput::FROM_FAILED_DECISION : null,
                'written_for_him' => $this->writtenForHim($entry, $proposal),
                'said_on_card' => $type instanceof SpokenAnswerType ? $this->saidOnCard($entry, $proposal, $type) : null,
            ];
            if ($isFailure) {
                $failed[$entry->id] = $proposal->id;
            }
            if ($isFailure && $this->kinds->stored($entry->kind) instanceof SystemInput) {
                $systemFailed[] = $proposal->id;
            }
            if ($isFailure && $type instanceof FailureFactsType) {
                $groups[$type->name()][$proposal->id] = $proposal;
            }
        }

        // Řetěz kroků (#352): co z něj už platí a proč další krok neprošel, u každého druhu návrhu stejně. Výsledek od systému
        // nemá větu rozhodnutí, důvod nese i u jednoho příkazu (#1820).
        $facts = $this->failedSteps->ofChains(array_values(array_unique($failed))) + $this->failedSteps->reasons($systemFailed);
        foreach ($groups as $name => $group) {
            $type = $this->types->get($name);
            if ($type instanceof FailureFactsType) {
                foreach ($type->failureFacts($group) as $proposalId => $details) {
                    $facts[$proposalId] = [...($facts[$proposalId] ?? []), ...$details];
                }
            }
        }
        foreach ($answers as $entryId => $answer) {
            $details = $facts[$failed[$entryId] ?? ''] ?? [];
            if ($details !== []) {
                $answers[$entryId] = [...$answer, 'in_reply_to' => [...($answer['in_reply_to'] ?? []), ...$details]];
            }
        }

        return $answers;
    }

    /**
     * Zapsal text záznamu kód za řemeslníka po vyřízení karty (`ProposalEntries`: „Schváleno, je to hotové.“, „Nechci to.“,
     * „Schváleno, ale nešlo to: …“, „Zrušeno, už to nechci.“)? Jeho jsou jen slova, která do karty dal, jak je uložená
     * odpověď nese ({@see Answer::wordsOf()}: vybraná možnost nebo vlastní text). Kde karta do rozhovoru píše jiný text než
     * uložený kód možnosti (karta učení: popisek rozsahu nebo „Ne“ místo `scope_type` / `discard`), za jeho slova nově
     * neplatí; to je bezpečnější směr. Věta za rozhodnutí za jeho slova ani výrok neplatí (#1823, pokus P1). Porovnává
     * se uložené pole, ne čeština.
     *
     * TODO(#1828): po vyřízení karty kód větu za něj už nepíše (výsledek od systému); příznak odstraní úklidový PR.
     */
    private function writtenForHim(ConversationEntry $entry, Proposal $proposal): bool
    {
        $kind = $this->kinds->stored($entry->kind);
        // Výsledek od systému text nemá; jeho slova u něj určuje jen {@see self::saidOnCard()}.
        if ($kind instanceof SystemInput) {
            return false;
        }

        return Answer::wordsOf($proposal->answer ?? []) !== $kind->view($entry)->text;
    }

    /**
     * Jediná definice, kdy je výsledek karty od systému jeho výrokem (ADR 0049 zásada 9: ťuknutí je jeho zpráva, #1828):
     * výsledek v jeho rozhovoru u karty, kterou na kartě vyřídil on sám (rozhodl on a odpověď nenese jeho zprávy
     * z rozhovoru), a jen když jeho uložená slova ({@see Answer::wordsOf()}: vybraná možnost) jsou i to, co karta říká,
     * že odpověděl ({@see SpokenAnswerType::spokenAnswer()}). Text, který zapsal kód (znění výsledku, „Schváleno…“), ani
     * kód možnosti, který karta řekne jinak (karta učení), jeho slova nejsou (#1823). Jinak `null`. Čte ji vstup tahu
     * (text a `id` pro tvrzení, z textu pak kontrola jeho slov `HisWordsInTurn`) i opora tvrzení `tradesman_said`.
     */
    private function saidOnCard(ConversationEntry $entry, Proposal $proposal, SpokenAnswerType $type): ?string
    {
        $answer = $proposal->answer ?? [];
        $words = Answer::wordsOf($answer);

        return $this->kinds->stored($entry->kind) instanceof SystemInput
            && $words !== null && Answer::messageOf($answer) === null && $words === $type->spokenAnswer($proposal)
            // TODO(#1613): odpověď dohody (část C) jeho výrok není, i když rozhodne za něj.
            && $this->cards->decider($proposal) === strtolower($entry->user_id)
            ? $words : null;
    }

    /** Kdy návrh vznikl, v pásmu `$timezone`. */
    public static function raisedAt(Proposal $proposal, string $timezone): ?string
    {
        return $proposal->created_at?->setTimezone($timezone)->format(DATE_ATOM);
    }

    /**
     * Jediné místo, kde se hledá návrh záznamu: návrhy, na které záznamy odkazují, podle ID. Čte ve
     * firmě z kontextu volajícího.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, Proposal>
     */
    public function referenced(array $entries): array
    {
        $ids = array_values(array_filter(array_map(fn (ConversationEntry $entry) => $entry->proposal_id, $entries)));
        $proposals = [];
        foreach ($ids === [] ? [] : Proposal::query()->whereKey($ids)->get() as $proposal) {
            $proposals[$proposal->id] = $proposal;
        }

        return $proposals;
    }
}
