<?php

namespace App\Domain\Assistant\Skips\ContactPerson;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Skips\CustomerStarted\CustomerStartedTurns;
use App\Domain\Assistant\Skips\TurnSkip;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Kontaktní osoba v místnosti zákazníka (#137, zakladatel 22. 12. 2026: „Ano, pro pilot stačí“): tah
 * se zákazníkem má rozsah zákazníka místnosti, takže by jí model řekl jeho faktury i jiné zakázky a její „nepište mi“ by
 * zapsal jemu. Když je mezi vstupy tahu zpráva autora, který není člověk místnosti, model se nezavolá.
 *
 * Navazující tah se slovy řemeslníka k její zprávě nevznikne ({@see CustomerFollowUp::contactAuthor()}): odpovídal by jí ve
 * stejném rozsahu. Slova jí Bára napíše z rozhovoru s řemeslníkem. Zpráva bez autora (skryté číslo) se
 * počítá za člověka místnosti; místnost bez člověka žádný cizí rozsah nemá.
 *
 * TODO(#137): až tah pozná rozsah jedné zakázky, Bára kontaktní osobě odpoví sama a pojistka zmizí.
 */
final readonly class ContactPersonSkip implements TurnSkip
{
    public function __construct(private CustomerStartedTurns $customerTurns, private TurnSources $sources, private TurnSubjects $subjects, private TurnModes $modes) {}

    public function name(): string
    {
        return 'contact_person';
    }

    public function reason(AssistantTurn $turn): ?FallbackReason
    {
        if (! in_array($turn->mode->value, $this->customerTurns->modes(), true)) {
            return null;
        }

        return CompanyContext::run($turn->companyId, fn (): bool => $this->contactWrote($turn)) ? FallbackReason::ContactPerson : null;
    }

    private function contactWrote(AssistantTurn $turn): bool
    {
        $customerId = RoomCustomer::of($turn->subjectId);
        if ($customerId === null) {
            return false;
        }
        $inputs = $this->sources->of($turn)->inputs($turn, $this->subjects->get($turn->subjectType), $this->modes->of($turn->mode)->sources());

        return RoomMessage::query()
            ->whereKey(array_map(fn (TurnInput $input): string => $input->id, $inputs->items))
            ->where('author_person_id', '<>', $customerId)
            ->exists();
    }
}
