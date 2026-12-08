<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Company\Company;
use App\Domain\Conversation\Blocks\BlockTypes;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryFacts;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\SystemInput;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\FailureFactsType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;
use App\Support\Text\Shortened;

/**
 * Záznam rozhovoru a návrh jako data pro model (tah nad rozhovorem, věta o změnách #461): kdo,
 * kdy a co. Co záznam obsahuje, říká modul druhu ({@see EntryKinds}); tady se podle druhu nevětví.
 *
 * @phpstan-import-type AnswerContext from TurnInput
 */
final readonly class EntryDigest
{
    /** Kolik znaků věty před nástrojem nese historie (moje volba, #806). */
    private const int THINKING_LENGTH = 200;

    public function __construct(private EntryKinds $kinds, private ProposalTypes $types, private CardOutcomes $outcomes, private BlockTypes $blocks, private FailedSteps $failedSteps) {}

    /**
     * Záznamy historie tahu: text, nebo výtah bloku ({@see BlockTypes::brief()}, #806), s větou, kterou
     * Bára napsala před nástrojem; návrh odkazem, krok s tím, co Bára udělala ({@see EntryFacts}). Řemeslníkova odpověď na otázku nese její
     * znění (#703), ať si parťák pamatuje, na co se ptal. Odkaz na vyřízenou kartu nese, jak dopadla
     * ({@see CardOutcomes}, #805). S `$citable` nese zpráva řemeslníka i své `id`, aby se o ni mohlo opřít tvrzení
     * (`tradesman_said`, #181); jinde (poznámky ze starší části rozhovoru) ID nepotřebují.
     *
     * @param  list<ConversationEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function briefs(array $entries, string $timezone, bool $citable = false): array
    {
        $tradesman = $citable ? $this->kinds->writtenBy(EntryAuthor::Tradesman) : [];
        $proposals = $this->referenced($entries);
        $answers = $this->answersOf(array_filter($entries, fn (ConversationEntry $entry) => $this->kinds->stored($entry->kind)->author() === EntryAuthor::Tradesman), $proposals);
        $outcomes = $this->outcomes->of($proposals, $this->answeredIn($entries, $answers));
        $facts = $this->facts($entries);

        return array_map(function (ConversationEntry $entry) use ($answers, $outcomes, $facts, $timezone, $tradesman): array {
            $view = $this->kinds->stored($entry->kind)->view($entry);
            $answer = $answers[$entry->id] ?? null;
            $question = $answer['in_reply_to'] ?? null;
            $proposalId = $question === null ? $entry->proposal_id : null;

            return $this->said($entry, $timezone, [
                'id' => in_array($entry->kind, $tradesman, true) ? $entry->id : null,
                'thinking' => $view->thinking === null ? null : Shortened::to($view->thinking->text, self::THINKING_LENGTH),
                'text' => $view->text,
                'block' => $view->block === null ? null : $this->blocks->brief($view->block)->body(),
                'in_reply_to' => $question,
                'from' => $answer['from'] ?? null,
                'proposal_id' => $proposalId,
                'outcome' => $outcomes[$proposalId ?? ''] ?? null,
                ...($facts[$entry->id] ?? []),
            ]);
        }, $entries);
    }

    /**
     * Návrhy, na které historie nese odpověď řemeslníka se zněním (`in_reply_to`): výsledek je nemusí opakovat.
     *
     * @param  list<ConversationEntry>  $entries
     * @param  array<string, array{in_reply_to: mixed, from: string|null}>  $answers
     * @return array<string, true>
     */
    private function answeredIn(array $entries, array $answers): array
    {
        $answered = [];
        foreach ($entries as $entry) {
            if ($entry->proposal_id !== null && ($answers[$entry->id]['in_reply_to'] ?? null) !== null) {
                $answered[$entry->proposal_id] = true;
            }
        }

        return $answered;
    }

    /**
     * Záznamy se vším, co z nich řemeslník vidí: blok se sloty a návrh, na který záznam odkazuje,
     * s druhem, stavem a obsahem, a co z něj ví jen model ({@see EntryFacts}).
     *
     * @param  list<ConversationEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function fulls(array $entries, string $timezone): array
    {
        $proposals = $this->referenced($entries);
        $facts = $this->facts($entries);

        return array_map(function (ConversationEntry $entry) use ($proposals, $facts, $timezone): array {
            $view = $this->kinds->stored($entry->kind)->view($entry);
            $proposal = $proposals[$entry->proposal_id ?? ''] ?? null;

            return $this->said($entry, $timezone, [
                'text' => $view->text,
                'block' => $view->block?->body(),
                'proposal' => $proposal === null ? null : $this->proposal($proposal, $timezone),
                ...($facts[$entry->id] ?? []),
            ]);
        }, $entries);
    }

    /**
     * Odpovědi na návrhy u vstupů tahu podle ID záznamu: na co se Bára ptala a kdy, případně fakta o neprovedení, a jestli text
     * zapsal kód za něj (`written_for_him`, #1823). Vstupem je i výsledek karty od systému ({@see SystemInput}, #1820).
     * Čas je v pásmu firmy, aby si Bára „středu“ z pondělní otázky ve čtvrtek nevyložila jako příští.
     * Co je znění a fakta, říká modul návrhu. Čte ve firmě z kontextu volajícího.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, array{in_reply_to: AnswerContext|null, from: string|null, written_for_him: bool}>
     */
    public function answers(array $entries): array
    {
        return $this->answersOf($entries, $this->referenced($entries));
    }

    /**
     * Výtah vyřízené karty jako v historii ({@see CardOutcomes}) u vstupu, který je výsledkem karty od systému ({@see SystemInput},
     * #1820). Bez zprávy zákazníka: obal vstupu je opora částek (#1717).
     *
     * @param  list<ConversationEntry>  $entries  vstupy tahu
     * @return array<string, array<string, mixed>> podle ID záznamu; záznam bez vyřízené karty chybí
     */
    public function systemOutcomes(array $entries): array
    {
        $system = array_filter($entries, fn (ConversationEntry $entry) => $this->kinds->stored($entry->kind) instanceof SystemInput);
        $outcomes = $system === [] ? [] : $this->outcomes->of($this->referenced(array_values($system)));

        return collect($system)->mapWithKeys(fn (ConversationEntry $entry) => [$entry->id => array_diff_key($outcomes[$entry->proposal_id ?? ''] ?? [], ['customer_message' => true])])->filter()->all();
    }

    /**
     * @param  array<int, ConversationEntry>  $entries
     * @param  array<string, Proposal>  $proposals  návrhy, na které záznamy odkazují
     * @return array<string, array{in_reply_to: AnswerContext|null, from: string|null, written_for_him: bool}>
     */
    private function answersOf(array $entries, array $proposals): array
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
                $answers[$entry->id] = ['in_reply_to' => null, 'from' => null, 'written_for_him' => $this->writtenForHim($entry, $proposal)];

                continue;
            }
            $question = $type instanceof SpokenAnswerType ? $type->spokenQuestion($proposal) : null;
            $isFailure = $proposal->outcome === SettlementOutcome::Failed;
            $answers[$entry->id] = [
                'in_reply_to' => $question === null ? null : ['question' => $question, 'asked_at' => $this->raisedAt($proposal, $timezone)],
                'from' => $isFailure ? TurnInput::FROM_FAILED_DECISION : null,
                'written_for_him' => $this->writtenForHim($entry, $proposal),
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
     */
    private function writtenForHim(ConversationEntry $entry, Proposal $proposal): bool
    {
        $own = Answer::wordsOf($proposal->answer ?? []);

        return $own !== $this->kinds->stored($entry->kind)->view($entry)->text;
    }

    /**
     * Návrh pro model: druh, stav, kdy vznikl a obsah (data, ne pokyny).
     *
     * @return array<string, mixed>
     */
    public function proposal(Proposal $proposal, string $timezone): array
    {
        return [
            'type' => $proposal->type,
            'status' => $proposal->status->value,
            'at' => $this->raisedAt($proposal, $timezone),
            'payload' => $proposal->payload,
        ];
    }

    private function raisedAt(Proposal $proposal, string $timezone): ?string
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
    private function referenced(array $entries): array
    {
        $ids = array_values(array_filter(array_map(fn (ConversationEntry $entry) => $entry->proposal_id, $entries)));
        $proposals = [];
        foreach ($ids === [] ? [] : Proposal::query()->whereKey($ids)->get() as $proposal) {
            $proposals[$proposal->id] = $proposal;
        }

        return $proposals;
    }

    /**
     * Data pro model od modulů druhů, které je mají ({@see EntryFacts}), po druzích najednou.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, array<string, mixed>> podle ID záznamu
     */
    public function facts(array $entries): array
    {
        $byKind = [];
        foreach ($entries as $entry) {
            $byKind[$entry->kind][] = $entry;
        }
        $facts = [];
        foreach ($byKind as $name => $group) {
            $kind = $this->kinds->stored($name);
            if ($kind instanceof EntryFacts) {
                $facts += $kind->facts($group);
            }
        }

        return $facts;
    }

    /**
     * @param  array<string, mixed>  $content
     * @return array<string, mixed>
     */
    private function said(ConversationEntry $entry, string $timezone, array $content): array
    {
        return array_filter([
            'author' => $this->kinds->stored($entry->kind)->author()->value,
            'at' => $entry->created_at->setTimezone($timezone)->format(DATE_ATOM),
            ...$content,
        ], fn (mixed $value) => $value !== null);
    }
}
