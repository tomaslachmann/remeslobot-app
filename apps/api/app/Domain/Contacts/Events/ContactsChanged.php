<?php

namespace App\Domain\Contacts\Events;

use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Events\Schema\Field;
use App\Domain\Events\TellsConversation;

/**
 * Událost nenese hash, číslo, odvozený klíč ani člověka: kdo má koho jako soukromý kontakt, se z logu poznat nesmí.
 *
 * Od verze 2 říká `change`, co řemeslník udělal (pro rozhovor, #2203); `null` = změna, o které se nehlásí nic
 * (sloučení a výmaz člověka, nabídnutá otázka, označení, které už platilo, synchronizace se stejným přístupem). Každá
 * změna vyplní jen své pole ({@see self::DETAILS}).
 */
final class ContactsChanged implements TellsConversation
{
    public const string ACCESS_CHANGED = 'contacts_access_changed';

    public const string PRIVACY_CHANGED = 'contact_privacy_changed';

    public const string QUESTION_ANSWERED = 'contact_question_answered';

    /** Pole popisu úkonu, když o žádný nejde; volající z nich vyplní ta svá. */
    public const array NO_CHANGE = ['change' => null, 'access' => null, 'private' => null, 'use_for_work' => null];

    /** Pole, které k úkonu patří; jiné pole payloadu se do faktů nedostane. */
    private const array DETAILS = [
        self::ACCESS_CHANGED => 'access',
        self::PRIVACY_CHANGED => 'private',
        self::QUESTION_ANSWERED => 'use_for_work',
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
            'change' => Field::oneOf(self::ACCESS_CHANGED, self::PRIVACY_CHANGED, self::QUESTION_ANSWERED)->nullable(),
            'access' => Field::oneOf(...SyncContacts::ACCESS)->nullable(),
            'private' => Field::boolean()->nullable(),
            'use_for_work' => Field::boolean()->nullable(),
        ];
    }

    public function toldFacts(array $events): array
    {
        $told = [];
        foreach ($events as $event) {
            $change = $event->payload['change'] ?? null;
            $detail = is_string($change) ? (self::DETAILS[$change] ?? null) : null;
            if ($detail !== null) {
                $told[$event->id] = ['action' => $change, $detail => $event->payload[$detail]];
            }
        }

        return $told;
    }
}
