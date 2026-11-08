<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Proposals\Proposal;

/**
 * Záznam rozhovoru a návrh jako data pro model (tah nad rozhovorem, věta o změnách #461): kdo,
 * kdy a co. Co záznam obsahuje, říká modul druhu ({@see EntryKinds}); tady se podle druhu nevětví.
 */
final readonly class EntryDigest
{
    public function __construct(private EntryKinds $kinds) {}

    /**
     * Záznam historie tahu: text, nebo jen druh bloku; krok jen odkazem. Návrh (`$proposal`, na který
     * záznam odkazuje) s obsahem: parťák si pamatuje, na co se ptal, i když je otázka už zodpovězená
     * (#703), jinak by odpověď „Jany Novákové“ neměla k čemu patřit.
     *
     * @return array<string, mixed>
     */
    public function brief(ConversationEntry $entry, string $timezone, ?Proposal $proposal = null): array
    {
        $view = $this->kinds->stored($entry->kind)->view($entry);

        return $this->said($entry, $timezone, [
            'text' => $view->text,
            'block' => $view->block?->type,
            'proposal_id' => $entry->proposal_id,
            'proposal' => $proposal === null ? null : $this->proposal($proposal, $timezone),
        ]);
    }

    /**
     * Návrhy, na které záznamy odkazují, podle ID. Čte ve firmě z kontextu volajícího.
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

    /**
     * Záznam se vším, co z něj řemeslník vidí: blok se sloty a návrh (`$proposal`, na který
     * záznam odkazuje) s druhem, stavem a obsahem.
     *
     * @return array<string, mixed>
     */
    public function full(ConversationEntry $entry, string $timezone, ?Proposal $proposal): array
    {
        $view = $this->kinds->stored($entry->kind)->view($entry);

        return $this->said($entry, $timezone, [
            'text' => $view->text,
            'block' => $view->block?->body(),
            'proposal' => $proposal === null ? null : $this->proposal($proposal, $timezone),
        ]);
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
