<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;
use App\Domain\Rooms\CustomerMessages\CustomerMessage;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Domain\Rooms\Outbound\ApprovedMessages;

/**
 * Záznam rozhovoru a návrh jako data pro model (tah nad rozhovorem, věta o změnách #461): kdo,
 * kdy a co. Co záznam obsahuje, říká modul druhu ({@see EntryKinds}); tady se podle druhu nevětví.
 */
final readonly class EntryDigest
{
    public function __construct(
        private EntryKinds $kinds,
        private ProposalTypes $types,
        private Proposals $proposals,
        private ApprovedMessages $sent,
        private CustomerMessages $messages,
    ) {}

    /**
     * Záznamy historie tahu: text, nebo jen druh bloku; návrh a krok jen odkazem. Řemeslníkova odpověď
     * na otázku nese její znění (#703), ať si parťák pamatuje, na co se ptal. Odkaz na vyřízenou kartu
     * nese, jak dopadla ({@see outcomes()}, #805): co s řemeslníkem vyřídila, má Bára v historii.
     *
     * @param  list<ConversationEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function briefs(array $entries, string $timezone): array
    {
        $proposals = $this->referenced($entries);
        $questions = $this->questionsOf($entries, $proposals);
        $outcomes = $this->outcomes($proposals);

        return array_map(function (ConversationEntry $entry) use ($questions, $outcomes, $timezone): array {
            $view = $this->kinds->stored($entry->kind)->view($entry);
            $question = $questions[$entry->id] ?? null;
            $proposalId = $question === null ? $entry->proposal_id : null;

            return $this->said($entry, $timezone, [
                'text' => $view->text,
                'block' => $view->block?->type,
                'in_reply_to' => $question,
                'proposal_id' => $proposalId,
                'outcome' => $outcomes[$proposalId ?? ''] ?? null,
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
     * Otázky, na které řemeslník záznamy odpovídá, podle ID záznamu: znění a kdy se parťák ptal, v
     * pásmu firmy. „Středu“ z pondělní otázky si ve čtvrtek nevyloží jako příští. Co je odpověď, říká
     * autor druhu záznamu a co je znění, modul druhu návrhu; odkaz parťáka na vlastní návrh odpovědí
     * není. Čte ve firmě z kontextu volajícího.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, array{question: string, asked_at: string|null}>
     */
    public function questionsAnswered(array $entries): array
    {
        return $this->questionsOf($entries, $this->referenced($entries));
    }

    /**
     * @param  list<ConversationEntry>  $entries
     * @param  array<string, Proposal>  $proposals  návrhy, na které záznamy odkazují
     * @return array<string, array{question: string, asked_at: string|null}>
     */
    private function questionsOf(array $entries, array $proposals): array
    {
        if ($proposals === []) {
            return [];
        }
        $timezone = Company::current()->timezone->name;
        $questions = [];
        foreach ($entries as $entry) {
            $proposal = $proposals[$entry->proposal_id ?? ''] ?? null;
            if ($proposal === null || $this->kinds->stored($entry->kind)->author() !== EntryAuthor::Tradesman) {
                continue;
            }
            $type = $this->types->get($proposal->type);
            $question = $type instanceof SpokenAnswerType ? $type->spokenQuestion($proposal) : null;
            if ($question !== null) {
                $questions[$entry->id] = ['question' => $question, 'asked_at' => $this->raisedAt($proposal, $timezone)];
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
            'at' => $this->raisedAt($proposal, $timezone),
            'payload' => $proposal->payload,
        ];
    }

    /**
     * Kdo a co chtěl jako data se zdrojem (kanál), stejně jako historie místnosti: text zákazníka je
     * nedůvěryhodný obsah, do modelu jde jen takhle.
     *
     * @return array<string, mixed>
     */
    public function customerMessage(CustomerMessage $message): array
    {
        return [
            'source' => $message->channel,
            ...($message->customer === null ? [] : ['customer' => $message->customer]),
            'text' => $message->text,
            ...($message->truncated ? ['truncated' => true] : []),
        ];
    }

    /**
     * Jak dopadly vyřízené karty mezi `$proposals` (#805): výsledek, zákazník a místnost, kterou má
     * subjekt, a co mu po schválení odešlo (kanál, text do {@see ApprovedMessages::MAX_LENGTH} znaků,
     * stav zprávy). Kdo a co chtěl, říká druh návrhu, jinak zpráva, na kterou odeslaná odpověď
     * odpovídá. Jen data: slova zákazníka i odeslaný text jsou obsah, ne pokyny. Čte ve firmě
     * z kontextu volajícího, takže místnost, zpráva ani člověk jiné firmy tu nejsou.
     *
     * @param  array<string, Proposal>  $proposals
     * @return array<string, array<string, mixed>> podle ID návrhu; otevřená karta chybí
     */
    private function outcomes(array $proposals): array
    {
        $settled = array_values(array_filter($proposals, fn (Proposal $proposal) => $proposal->outcome !== null));
        if ($settled === []) {
            return [];
        }
        $rooms = $this->proposals->customerRoomsOf($settled);
        $asked = $this->proposals->customerMessagesOf($settled);
        $sent = $this->sent->ofProposals(array_map(fn (Proposal $proposal) => strtolower($proposal->id), $settled));
        $repliedTo = $this->messages->ofIds(array_values(array_unique(array_filter(array_column($sent, 'reply_to_id')))));

        $outcomes = [];
        foreach ($settled as $proposal) {
            $room = $rooms[$proposal->id] ?? null;
            $message = $sent[strtolower($proposal->id)] ?? null;
            $replied = $message === null ? null : $repliedTo[$message['reply_to_id'] ?? ''] ?? null;
            $customerMessage = $asked[$proposal->id] ?? ($replied?->isIn($message['room_id'] ?? '') === true ? $replied : null);

            $outcomes[$proposal->id] = array_filter([
                'result' => $proposal->outcome?->value,
                'customer' => $room['customer']->display_name ?? null,
                'room_id' => $room['room_id'] ?? null,
                'channel' => $message['channel'] ?? null,
                'sent' => $message === null ? null : array_filter([
                    'text' => $message['text'],
                    'truncated' => $message['truncated'] ? true : null,
                    'status' => $message['status'],
                ], fn (mixed $value) => $value !== null),
                'customer_message' => $customerMessage === null ? null : $this->customerMessage($customerMessage),
            ], fn (mixed $value) => $value !== null);
        }

        return $outcomes;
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
