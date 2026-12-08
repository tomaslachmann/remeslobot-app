<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Conversation\Blocks\BlockTypes;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryFacts;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Proposals\Proposal;
use App\Support\Text\Shortened;

/**
 * Záznam rozhovoru a návrh jako data pro model (tah nad rozhovorem, věta o změnách #461): kdo,
 * kdy a co. Co záznam obsahuje, říká modul druhu ({@see EntryKinds}); tady se podle druhu nevětví.
 * Odpovědi na karty u záznamů skládá {@see CardAnswers}.
 */
final readonly class EntryDigest
{
    /** Kolik znaků věty před nástrojem nese historie (moje volba, #806). */
    private const int THINKING_LENGTH = 200;

    public function __construct(private EntryKinds $kinds, private CardAnswers $answers, private CardOutcomes $outcomes, private BlockTypes $blocks) {}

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
        $proposals = $this->answers->referenced($entries);
        $answers = $this->answers->of(array_filter($entries, fn (ConversationEntry $entry) => $this->kinds->stored($entry->kind)->author() === EntryAuthor::Tradesman), $proposals);
        $outcomes = $this->outcomes->of($proposals, $this->answeredIn($entries, $answers));
        $facts = $this->facts($entries);
        $carriers = $this->outcomeCarriers($entries, $answers);

        return array_map(function (ConversationEntry $entry) use ($answers, $outcomes, $facts, $timezone, $tradesman, $carriers): array {
            $view = $this->kinds->stored($entry->kind)->view($entry);
            $answer = $answers[$entry->id] ?? null;
            $question = $answer['in_reply_to'] ?? null;
            $proposalId = $question === null ? $entry->proposal_id : null;
            $outcome = $proposalId !== null && ($carriers[$proposalId] ?? null) === $entry->id ? $outcomes[$proposalId] ?? null : null;

            return $this->said($entry, $timezone, [
                'id' => in_array($entry->kind, $tradesman, true) ? $entry->id : null,
                'thinking' => $view->thinking === null ? null : Shortened::to($view->thinking->text, self::THINKING_LENGTH),
                'text' => $view->text,
                'block' => $view->block === null ? null : $this->blocks->brief($view->block)->body(),
                'in_reply_to' => $question,
                'from' => $answer['from'] ?? null,
                'proposal_id' => $proposalId,
                'outcome' => $outcome,
                ...($facts[$entry->id] ?? []),
            ]);
        }, $entries);
    }

    /**
     * Který záznam nese výsledek karty: poslední, který na ni odkazuje bez znění otázky (odkaz na kartu, pak výsledek od
     * systému, #1828). Výsledek je v historii jednou, ne u odkazu i u výsledku.
     *
     * @param  list<ConversationEntry>  $entries
     * @param  array<string, array{in_reply_to: mixed, from: string|null}>  $answers
     * @return array<string, string> ID záznamu podle ID karty
     */
    private function outcomeCarriers(array $entries, array $answers): array
    {
        $carriers = [];
        foreach ($entries as $entry) {
            if ($entry->proposal_id !== null && ($answers[$entry->id]['in_reply_to'] ?? null) === null) {
                $carriers[$entry->proposal_id] = $entry->id;
            }
        }

        return $carriers;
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
        $proposals = $this->answers->referenced($entries);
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
     * Návrh pro model: druh, stav, kdy vznikl a obsah (data, ne pokyny).
     *
     * @return array<string, mixed>
     */
    public function proposal(Proposal $proposal, string $timezone): array
    {
        return [
            'type' => $proposal->type,
            'status' => $proposal->status->value,
            'at' => CardAnswers::raisedAt($proposal, $timezone),
            'payload' => $proposal->payload,
        ];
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
