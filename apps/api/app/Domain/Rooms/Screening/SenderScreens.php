<?php

namespace App\Domain\Rooms\Screening;

use App\Domain\People\Identifiers\Identifier;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr modulů {@see SenderScreen} (pod {@see RoomsServiceProvider::SENDER_SCREENS}).
 *
 * @extends NamedRegistry<SenderScreen>
 */
final class SenderScreens extends NamedRegistry
{
    /**
     * Jméno prvního modulu, který odesílatele vyřadí, jinak `null`.
     */
    public function excluding(Identifier $sender, ?string $recipientUserId): ?string
    {
        foreach ($this->all() as $screen) {
            if ($screen->excludes($sender, $recipientUserId)) {
                return $screen->name();
            }
        }

        return null;
    }

    /** Zpráva, kterou vyřadil filtr `$screen`: filtr se značkou {@see HoldsMessage} ji smí odložit, jinak se zahodí. */
    public function hold(string $screen, IncomingMessage $message): void
    {
        $module = $this->get($screen);
        if ($module instanceof HoldsMessage) {
            $module->hold($message);
        }
    }

    protected function kind(): string
    {
        return 'Filtr odesílatelů';
    }

    protected function type(): string
    {
        return SenderScreen::class;
    }
}
