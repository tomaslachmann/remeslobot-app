<?php

namespace App\Domain\Assistant\Tools\Remember\Subjects\Person;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\Remember\Subjects\RememberSubject;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Memories\Memory;
use App\Domain\Memories\MemorySubject;
use App\Domain\People\Person;

/**
 * Paměť o člověku („zvonit dvakrát, mají psa“). Zapíše se jen k člověku určenému jistě, stejně
 * jako u `name_person` ({@see PersonTargets::certain()}): část jména může mířit na někoho jiného
 * a fakt o cizím člověku by se pak vybavil u nesprávného zákazníka. Jinak Bára dostane kandidáty.
 */
final readonly class PersonSubject implements RememberSubject
{
    /** Kolik lidí, které jméno neurčuje jistě, Bára dostane na výběr. */
    private const int CANDIDATES = 5;

    private const string AFTER_CANDIDATES = 'Nic se neuložilo. Sedí-li řemeslníkova věta na jediného kandidáta, pošli remember znovu s jeho person_id. '
        .'Když je jich víc nebo věta nesedí, zeptej se řemeslníka, koho myslí.';

    private const string NO_NAME = 'Chybí name. Nic se neuložilo; pošli remember znovu se jménem člověka, o kterém řemeslník mluví.';

    private const string NOBODY = PersonTargets::NOBODY.' Nic se neuložilo.';

    public function name(): string
    {
        return MemorySubject::Person->value;
    }

    public function resolve(ToolCall $call, ToolRun $run): string|ToolOutcome
    {
        if (self::blank($call->input['name'] ?? null) && self::blank($call->input['person_id'] ?? null)) {
            return ToolOutcome::error(self::NO_NAME);
        }
        [$person, $candidates] = PersonTargets::certain($call, self::CANDIDATES);

        return match (true) {
            $person !== null => $person->id,
            $candidates === [] => new ToolOutcome(self::NOBODY),
            default => PersonTargets::unresolved(RememberTool::NAME, $candidates, self::AFTER_CANDIDATES),
        };
    }

    public function savedTo(Memory $memory): array
    {
        return ['about' => 'člověk', 'name' => Person::query()->with('identifiers')->find($memory->person_id)?->shownName()];
    }

    private static function blank(mixed $value): bool
    {
        return ! is_string($value) || trim($value) === '';
    }
}
