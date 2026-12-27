<?php

namespace Tests\Support\Conversation;

use App\Domain\Conversation\Stream\ConversationStream;

/**
 * Stream do aplikace v testu: zapamatuje si, komu a co by gateway poslala. `$accepts = false`
 * hraje gateway, která zprávu nepřevzala.
 */
final class RecordingStream implements ConversationStream
{
    /** @var list<array{company: string, user: string, message: array<string, mixed>}> */
    public static array $published = [];

    public static bool $accepts = true;

    public static function install(): void
    {
        self::$published = [];
        self::$accepts = true;
        app()->bind(ConversationStream::class, self::class);
    }

    public function publish(string $companyId, string $userId, array $message): bool
    {
        self::$published[] = ['company' => $companyId, 'user' => $userId, 'message' => $message];

        return self::$accepts;
    }

    /**
     * Zprávy streamu jako `typ:obsah` (`text_delta:…`, `thinking_delta:…`, `done:end_turn`, `text_retracted:`, `entry_added:3`,
     * `proposal_raised`, `entries_erased`).
     *
     * @return list<string>
     */
    public static function messages(): array
    {
        return array_map(fn (array $sent) => self::describe($sent['message']), self::$published);
    }

    /** Text, který aplikace během tahu dostala po kouscích. */
    public static function streamedText(): string
    {
        return implode('', array_map(
            fn (array $sent) => $sent['message']['type'] === 'turn_event' && $sent['message']['event']['type'] === 'text_delta' ? $sent['message']['event']['text'] : '',
            self::$published,
        ));
    }

    /** @param  array<string, mixed>  $message */
    private static function describe(array $message): string
    {
        if ($message['type'] === 'entry_added') {
            return 'entry_added:'.$message['seq'];
        }
        if (in_array($message['type'], ['proposal_raised', 'entries_erased'], true)) {
            return $message['type'];
        }
        $event = $message['event'];

        return $event['type'].':'.match ($event['type']) {
            'text_delta', 'thinking_delta' => $event['text'],
            'done' => $event['stop_reason'],
            default => $event['category'] ?? '',
        };
    }
}
