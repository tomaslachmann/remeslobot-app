<?php

namespace App\Domain\Proposals\Commands\RememberCustomerNote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Result;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\MemoryKind;
use App\Domain\Memories\MemoryOrigin;
use App\Domain\Memories\MemorySubject;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Řemeslník u poznámky od zákazníka zvolil „Zapamatovat“ (CONTEXT: Paměť; rozhodnutí manažera
 * G3 k #345, #873): Bára si slova zákazníka `{text}` zapamatuje o člověku, kterého se otázka
 * týká, s původem „od zákazníka“ a odkazem na otázku, ze které paměť vznikla. Běží za
 * řemeslníka, který odpověděl: zákazník sám Báře do paměti nic nedá.
 *
 * Druh paměti je vždy fakt: poznámka druh nenese a kód slova zákazníka nečte (manažer
 * 10. 11. 2026). Otázka bez člověka (skryté číslo) paměť nezapíše a skončí „neprovedeno“
 * (`invalid_subject`): slova zákazníka nepatří do paměti společné celé firmě (manažer
 * 10. 11. 2026). Příkaz to odmítne sám, dřív než akci zavolá: odmítnutá akce by slova zákazníka
 * nechala ve vstupu svého záznamu a bez paměti by je odtud nikdo nenechal zapomenout (#907).
 * O kom paměť je, se čte až ve chvíli odpovědi: když řemeslník místnost mezitím přiřadil
 * člověku, Bára si poznámku zapamatuje o něm.
 */
final readonly class RememberCustomerNoteCommand implements DeferredCommand
{
    public const string NAME = 'remember_customer_note';

    /** Kód odmítnutí poznámky z místnosti bez člověka; stejný, jakým by ji odmítla akce paměti. */
    public const string NO_PERSON = 'invalid_subject';

    public function __construct(private Actions $actions, private ProposalSubjects $subjects) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['text'], [], 'invalid_payload');
        PayloadFields::text($input, 'text', 'invalid_payload');
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{text: string} $input */
        $input = $command->input;
        $personId = $this->subjects->get($command->subject->type)->customerId($command->subject->id);

        if ($personId === null) {
            return new Result(Outcome::Rejected, null, ['code' => self::NO_PERSON], 'Nevím, kdo to řekl, takže si to nemám ke komu zapamatovat.');
        }

        return $this->actions->run($actor, new RememberMemory(
            MemorySubject::Person->value,
            $personId,
            MemoryKind::Fact->value,
            $input['text'],
            MemoryOrigin::FromCustomer->value,
            originRef: $command->proposalId,
        ), $command->idempotencyKey);
    }
}
