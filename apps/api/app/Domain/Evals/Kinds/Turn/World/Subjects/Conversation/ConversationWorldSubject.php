<?php

namespace App\Domain\Evals\Kinds\Turn\World\Subjects\Conversation;

use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\TextAssistant\QuickReplies;
use App\Domain\Evals\Kinds\Turn\World\Subjects\WorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposals;
use App\Support\Tenancy\UserContext;

/**
 * Rozhovor řemeslníka s parťákem v aplikaci (#219), který začal seed `fixtures.tradesman_messages`.
 * Přepis jsou záznamy rozhovoru tak, jak je vidí aplikace: kdo psal (`tradesman`, `assistant`),
 * kanál `app` a text, blok jako JSON (druh a sloty), návrh jako JSON z výpisu návrhů v aplikaci
 * (druh, obsah a odpovědi, #481), rychlé odpovědi pod textem Báry jako řádky „– možnost“ (#1816). Ostatní odkazy bez textu jsou jejich druh, stejně jako návrh,
 * který už nečeká: výpis ho neukazuje.
 */
final readonly class ConversationWorldSubject implements WorldSubject
{
    /** Kanál záznamů rozhovoru v přepisu. */
    public const string CHANNEL = 'app';

    public function __construct(private string $userId) {}

    public function type(): string
    {
        return ConversationTurnSubject::NAME;
    }

    public function id(): string
    {
        return $this->userId;
    }

    public function roomId(): ?string
    {
        return null;
    }

    public function transcript(TurnWorld $world): array
    {
        $kinds = app(EntryKinds::class);
        $proposals = app(Proposals::class);
        [$entries, $waiting] = UserContext::run($this->userId, fn (): array => $world->read(fn (): array => [ConversationEntry::query()->orderBy('seq')->get()->all(), $proposals->waiting(listing: Listing::Everything)]));
        $bodies = [];

        foreach ($waiting as $open) {
            $bodies[$open->proposal->id] = self::proposalBody($open);
        }

        return array_values(array_map(fn (ConversationEntry $entry) => self::line($kinds, $entry, $bodies), $entries));
    }

    /**
     * @param  array<string, string>  $proposals  obsah čekajících návrhů podle ID
     * @return array{from: string, channel: string, body: string}
     */
    private static function line(EntryKinds $kinds, ConversationEntry $entry, array $proposals): array
    {
        $kind = $kinds->stored($entry->kind);
        $view = $kind->view($entry);
        $block = $view->block === null ? null : self::json(['type' => $view->block->type, 'slots' => $view->block->slots]);

        $body = $view->text ?? $block ?? $proposals[(string) $entry->proposal_id] ?? $entry->kind;
        // Možnosti otázky v odpovědi (#1816) nejsou karta, ale tlačítka pod textem: soudce je vidí jako řádky pod ním.
        $options = QuickReplies::stored($entry->body) ?? [];

        return ['from' => $kind->author()->value, 'channel' => self::CHANNEL, 'body' => implode("\n", [$body, ...array_map(fn (string $option) => "– {$option}", $options)])];
    }

    private static function proposalBody(OpenProposal $open): string
    {
        return self::json([
            'type' => $open->proposal->type,
            'payload' => $open->proposal->payload,
            'answer_options' => $open->options->choices,
            'free_text_field' => $open->options->freeTextField,
        ]);
    }

    /** @param  array<string, mixed>  $value */
    private static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
