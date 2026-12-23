<?php

namespace App\Domain\Drawer\Sections\StepLog;

use App\Domain\Assistant\Thinking\ThinkingLog;
use App\Domain\Costs\Cost;
use App\Domain\People\Person;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\UndoDeadline;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\RuleVersion;
use App\Domain\Steps\AssistantStep;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Řádek deníku (návrh 11h): krok parťáka a to, čeho se týká. `proposal` je návrh, ze kterého krok
 * vznikl, `message` zpráva zákazníkovi, kterou krok nese, `roomId` a `customer` místnost zákazníka
 * a její člověk (jako u výpisu návrhů). `undoUntil` je konec okna na vrácení té zprávy
 * ({@see UndoDeadline}); `null`, když vrátit nejde: krok zprávu nemá, nebo už k zákazníkovi
 * odešla či odejít nemůže. `at` je čas zápisu kroku v pásmu firmy. `undoable` říká, jestli krok teď jde vrátit
 * z deníku (`StepUndos`, #1549); zpráva se vrací svou cestou podle `undoUntil`. `cost` je náklad kroku (#1546),
 * i zrušený, s názvem zakázky. `thought` je myšlení tahu, ze kterého krok vznikl ({@see ThinkingLog}, #197): podněty a
 * rozhodnutí; `null` u kroku, který z myšlení není. `agreement` je dohoda, podle které takový krok vznikl (#1219).
 *
 * @phpstan-import-type Thought from ThinkingLog
 */
final readonly class StepLogEntry
{
    public function __construct(
        public AssistantStep $step,
        public CarbonInterface $at,
        public ?Proposal $proposal,
        public ?RoomMessage $message,
        public ?string $roomId,
        public ?Person $customer,
        public ?CarbonImmutable $undoUntil,
        public bool $undoable,
        public ?Cost $cost,
        /** @var Thought|null */
        public ?array $thought = null,
        public ?RuleVersion $agreement = null,
    ) {}
}
