<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Company\Company;
use App\Domain\Conversation\Blocks\BlockTypes;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryFacts;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Proposals\Execution\CardEffects;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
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

    public function __construct(private EntryKinds $kinds, private ProposalTypes $types, private CardOutcomes $outcomes, private BlockTypes $blocks, private CardEffects $effects) {}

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
        $answers = $this->answersOf($entries, $proposals);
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
     * Výsledek vyřízené karty, na kterou záznam odkazuje, s časem otázky ({@see CardOutcomes}): vstup tahu z výsledku
     * karty od systému (ADR 0049 zásada 4, #1820). Záznam bez vyřízené karty chybí. Čte ve firmě z kontextu volajícího.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, array<string, mixed>> podle ID záznamu
     */
    public function cardOutcomes(array $entries): array
    {
        $proposals = $this->referenced($entries);
        $outcomes = $this->outcomes->of($proposals);
        $timezone = $outcomes === [] ? null : Company::current()->timezone->name;
        $byEntry = [];
        foreach ($entries as $entry) {
            $proposal = $proposals[$entry->proposal_id ?? ''] ?? null;
            if ($proposal !== null && $timezone !== null && isset($outcomes[$proposal->id])) {
                $byEntry[$entry->id] = array_filter(['proposal_id' => $proposal->id, 'asked_at' => $this->raisedAt($proposal, $timezone), ...$outcomes[$proposal->id]], fn (mixed $value) => $value !== null);
            }
        }

        return $byEntry;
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
     * Odpovědi na návrhy podle ID záznamu: na co se Bára ptala a kdy, případně fakta o neprovedení.
     * Čas je v pásmu firmy, aby si Bára „středu“ z pondělní otázky ve čtvrtek nevyložila jako příští.
     * Co je znění a fakta, říká modul návrhu. Čte ve firmě z kontextu volajícího.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, array{in_reply_to: AnswerContext|null, from: string|null}>
     */
    public function answers(array $entries): array
    {
        return $this->answersOf($entries, $this->referenced($entries));
    }

    /**
     * @param  list<ConversationEntry>  $entries
     * @param  array<string, Proposal>  $proposals  návrhy, na které záznamy odkazují
     * @return array<string, array{in_reply_to: AnswerContext|null, from: string|null}>
     */
    private function answersOf(array $entries, array $proposals): array
    {
        if ($proposals === []) {
            return [];
        }
        $timezone = Company::current()->timezone->name;
        $answers = [];
        $failed = [];
        $failedCards = [];
        foreach ($entries as $entry) {
            $proposal = $proposals[$entry->proposal_id ?? ''] ?? null;
            // Druh karty, který registr už nezná (stará karta v historii), odpověď nemá.
            $type = $proposal === null ? null : $this->types->find($proposal->type);
            if ($proposal === null || $type === null || $this->kinds->stored($entry->kind)->author() !== EntryAuthor::Tradesman) {
                continue;
            }
            $question = $type instanceof SpokenAnswerType ? $type->spokenQuestion($proposal) : null;
            $isFailure = $proposal->outcome === SettlementOutcome::Failed;
            $answers[$entry->id] = [
                'in_reply_to' => $question === null ? null : ['question' => $question, 'asked_at' => $this->raisedAt($proposal, $timezone)],
                'from' => $isFailure ? TurnInput::FROM_FAILED_DECISION : null,
            ];
            if ($isFailure) {
                $failed[$entry->id] = $proposal->id;
                $failedCards[$proposal->id] = $proposal;
            }
        }

        // Řetěz kroků (#352) a fakta druhu karty: jedno místo s výsledkem karty od systému ({@see CardEffects::failures()}).
        $facts = $this->effects->failures(array_values($failedCards));
        foreach ($answers as $entryId => $answer) {
            $details = $facts[$failed[$entryId] ?? ''] ?? [];
            if ($details !== []) {
                $answers[$entryId] = [...$answer, 'in_reply_to' => [...($answer['in_reply_to'] ?? []), ...$details]];
            }
        }

        return $answers;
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
