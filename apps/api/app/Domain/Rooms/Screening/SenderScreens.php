<?php

namespace App\Domain\Rooms\Screening;

use App\Domain\People\Identifiers\Identifier;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\UniqueNames;

/**
 * Registr modulů {@see SenderScreen} (pod {@see RoomsServiceProvider::SENDER_SCREENS}).
 */
final class SenderScreens
{
    /** @var array<string, SenderScreen> */
    private array $screens;

    /**
     * @param  iterable<SenderScreen>  $screens
     */
    public function __construct(iterable $screens)
    {
        $this->screens = UniqueNames::index($screens, fn (SenderScreen $screen) => $screen->name(), 'Filtr odesílatelů');
    }

    /**
     * Jméno prvního modulu, který odesílatele vyřadí, jinak `null`.
     */
    public function excluding(Identifier $sender): ?string
    {
        foreach ($this->screens as $name => $screen) {
            if ($screen->excludes($sender)) {
                return $name;
            }
        }

        return null;
    }
}
