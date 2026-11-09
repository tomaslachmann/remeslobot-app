<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\FailureFactsType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;
use App\Domain\Rooms\CustomerMessages\CustomerMessage;

/**
 * Záznam rozhovoru a návrh jako data pro model (tah nad rozhovorem, věta o změnách #461): kdo,
 * kdy a co. Co záznam obsahuje, říká modul druhu ({@see EntryKinds}); tady se podle druhu nevětví.
 *
 * @phpstan-import-type AnswerContext from TurnInput
 */
final readonly class EntryDigest
{
    public function __construct(private EntryKinds $kinds, private ProposalTypes $types, private CardOutcomes $outcomes) {}

    /**
     * Záznamy historie tahu: text, nebo jen druh bloku; návrh a krok jen odkazem. Řemeslníkova odpověď
     * na otázku nese její znění (#703), ať si parťák pamatuje, na co se ptal. Odkaz na vyřízenou kartu
     * nese, jak dopadla ({@see CardOutcomes}, #805).
     *
     * @param  list<ConversationEntry>  $entries
     * @return list<array<string, mixed>>
     */
    public function briefs(array $entries, string $timezone): array
    {
        $answers = $this->answers($entries);
        $outcomes = $this->outcomes->of($this->referenced($entries));

        return array_map(function (ConversationEntry $entry) use ($answers, $outcomes, $timezone): array {
            $view = $this->kinds->stored($entry->kind)->view($entry);
            $answer = $answers[$entry->id] ?? null;
            $question = $answer['in_reply_to'] ?? null;
            $proposalId = $question === null ? $entry->proposal_id : null;

            return $this->said($entry, $timezone, [
                'text' => $view->text,
                'block' => $view->block?->type,
                'in_reply_to' => $question,
                'from' => $answer['from'] ?? null,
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
     * Odpovědi na návrhy podle ID záznamu: na co se Bára ptala a kdy, případně fakta o neprovedení.
     * Čas je v pásmu firmy, aby si Bára „středu“ z pondělní otázky ve čtvrtek nevyložila jako příští.
     * Co je znění a fakta, říká modul návrhu. Čte ve firmě z kontextu volajícího.
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, array{in_reply_to: AnswerContext|null, from: string|null}>
     */
    public function answers(array $entries): array
    {
        $proposals = $this->referenced($entries);
        if ($proposals === []) {
            return [];
        }
        $timezone = Company::current()->timezone->name;
        $answers = [];
        $failed = [];
        $groups = [];
        foreach ($entries as $entry) {
            $proposal = $proposals[$entry->proposal_id ?? ''] ?? null;
            if ($proposal === null || $this->kinds->stored($entry->kind)->author() !== EntryAuthor::Tradesman) {
                continue;
            }
            $type = $this->types->get($proposal->type);
            $question = $type instanceof SpokenAnswerType ? $type->spokenQuestion($proposal) : null;
            $isFailure = $proposal->outcome === SettlementOutcome::Failed;
            $answers[$entry->id] = [
                'in_reply_to' => $question === null ? null : ['question' => $question, 'asked_at' => $this->raisedAt($proposal, $timezone)],
                'from' => $isFailure ? TurnInput::FROM_FAILED_DECISION : null,
            ];
            if ($isFailure && $type instanceof FailureFactsType) {
                $failed[$entry->id] = $proposal->id;
                $groups[$type->name()][$proposal->id] = $proposal;
            }
        }

        $facts = [];
        foreach ($groups as $name => $group) {
            $type = $this->types->get($name);
            if ($type instanceof FailureFactsType) {
                $facts += $type->failureFacts($group);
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
     * nedůvěryhodný obsah, do modelu jde jen takhle (čekající i vyřízené karty).
     *
     * @return array<string, mixed>
     */
    public static function customerMessage(CustomerMessage $message): array
    {
        return [
            'source' => $message->channel,
            ...($message->customer === null ? [] : ['customer' => $message->customer]),
            'text' => $message->text,
            ...($message->truncated ? ['truncated' => true] : []),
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
