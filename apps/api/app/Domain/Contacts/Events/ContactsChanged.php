<?php

namespace App\Domain\Contacts\Events;

use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\TellsConversation;
use Illuminate\Support\Arr;

/**
 * Událost nenese hash, číslo, odvozený klíč ani člověka: kdo má koho jako soukromý kontakt, se z logu poznat nesmí.
 *
 * Od verze 2 říká `change`, co řemeslník udělal (pro rozhovor, #2203); `null` = změna, o které se nehlásí nic
 * (sloučení a výmaz člověka, odebrání přístupu, nabídnutá otázka, synchronizace beze změny). Ostatní pole vyplní
 * jen změna, které patří. `added_numbers` a `removed_numbers` jsou počty otisků čísel v dávce, ne kontaktů.
 */
final class ContactsChanged implements TellsConversation
{
    public const string SYNCED = 'contacts_synced';

    public const string PRIVACY_CHANGED = 'contact_privacy_changed';

    public const string QUESTION_ANSWERED = 'contact_question_answered';

    /** Pole popisu úkonu, když o žádný nejde; volající z nich vyplní ta svá. */
    public const array NO_CHANGE = [
        'change' => null, 'access' => null, 'added_numbers' => null, 'removed_numbers' => null,
        'full_list' => null, 'private' => null, 'use_for_work' => null,
    ];

    public function name(): string
    {
        return 'contacts.changed';
    }

    public function version(): int
    {
        return 2;
    }

    public function aggregate(): string
    {
        return 'contact_sync';
    }

    public function payload(): array
    {
        return [
            'version' => Field::integer(),
            'change' => Field::oneOf(self::SYNCED, self::PRIVACY_CHANGED, self::QUESTION_ANSWERED)->nullable(),
            'access' => Field::oneOf(...SyncContacts::ACCESS)->nullable(),
            'added_numbers' => Field::integer()->nullable(),
            'removed_numbers' => Field::integer()->nullable(),
            'full_list' => Field::boolean()->nullable(),
            'private' => Field::boolean()->nullable(),
            'use_for_work' => Field::boolean()->nullable(),
        ];
    }

    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            $change = $event->payload['change'] ?? null;
            if ($change !== null) {
                /** @var array<string, mixed> $details */
                $details = array_filter(Arr::except($event->payload, ['version', 'change']), fn (mixed $value) => $value !== null);
                $told[$event->id] = ['action' => $change, ...$details];
            }
        }

        return $told;
    }
}
