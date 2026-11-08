<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;

/**
 * Záznam rozhovoru a návrh jako data pro model (tah nad rozhovorem, věta o změnách #461): kdo,
 * kdy a co. Co záznam obsahuje, říká modul druhu ({@see EntryKinds}); tady se podle druhu nevětví.
 */
final readonly class EntryDigest
{
    public function __construct(private EntryKinds $kinds, private ProposalTypes $types) {}

    /**
     * Záznamy historie tahu: text, nebo jen druh bloku; návrh a krok jen odkazem. Řemeslníkova odpověď
     * na otázku nese její znění (#703), ať si parťák pamatuje, na co se ptal.
     *
     * @param  list<ConversationEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function briefs(array $entries, string $timezone): array
    {
        $questions = $this->questionsAnswered($entries);

        return array_map(function (ConversationEntry $entry) use ($questions, $timezone): array {
            $view = $this->kinds->stored($entry->kind)->view($entry);
            $question = $questions[$entry->id] ?? null;

            return $this->said($entry, $timezone, [
                'text' => $view->text,
                'block' => $view->block?->type,
                'in_reply_to' => $question,
                'proposal_id' => $question === null ? $entry->proposal_id : null,
            ]);
        }, $entries);
    }

    /**
     * Záznamy se vším, co z nich řemeslník vidí: blok se sloty a návrh, na který záznam odkazuje,
     * s druhem, stavem a obsahem.
     *
     * @param  list<ConversationEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function fulls(array $entries, string $timezone): array
    {
        $proposals = $this->referenced($entries);

        return array_map(function (ConversationEntry $entry) use ($proposals, $timezone): array {
            $view = $this->kinds->stored($entry->kind)->view($entry);
            $proposal = $proposals[$entry->proposal_id ?? ''] ?? null;

            return $this->said($entry, $timezone, [
                'text' => $view->text,
                'block' => $view->block?->body(),
                'proposal' => $proposal === null ? null : $this->proposal($proposal, $timezone),
            ]);
        }, $entries);
    }

    /**
     * Znění otázek, na které řemeslník záznamy odpovídá, podle ID záznamu. Co je odpověď, říká autor
     * druhu záznamu a co je znění, modul druhu návrhu; odkaz parťáka na vlastní návrh odpovědí není.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, string>
     */
    public function questionsAnswered(array $entries): array
    {
        $proposals = $this->referenced($entries);
        $questions = [];
        foreach ($entries as $entry) {
            $proposal = $proposals[$entry->proposal_id ?? ''] ?? null;
            if ($proposal === null || $this->kinds->stored($entry->kind)->author() !== EntryAuthor::Tradesman) {
                continue;
            }
            $type = $this->types->get($proposal->type);
            $question = $type instanceof SpokenAnswerType ? $type->spokenQuestion($proposal) : null;
            if ($question !== null) {
                $questions[$entry->id] = $question;
            }
        }

        return $questions;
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
            'at' => $proposal->created_at?->setTimezone($timezone)->format(DATE_ATOM),
            'payload' => $proposal->payload,
        ];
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
