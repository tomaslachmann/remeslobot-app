<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\InAppointmentsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\InMoneyArea;
use Tests\Support\Proposals;

/**
 * Karty testovacího příkazu `test_area_step`: po souhlasu by provedl akci v oblasti ze vstupu (`money`, `appointments`),
 * o které rozhoduje dohoda, případně o zákazníkovi ze vstupu. Testy řady schválení (#264) tak nezávisí na fakturách
 * a termínech.
 */
final class AreaStepCards
{
    public static function register(): void
    {
        $command = new class implements DeferredCommand, GrantedByAgreement
        {
            public function name(): string
            {
                return 'test_area_step';
            }

            public function validate(array $input, SubjectRef $subject): void {}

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
                return new Result(Outcome::Ok, null);
            }

            public function grantedActions(array $input): array
            {
                $customer = $input['customer'] ?? null;

                return [($input['area'] ?? null) === 'money'
                    ? new class($customer) implements Action, ConcernsCustomer, HasTargets, InMoneyArea
                    {
                        public function __construct(private ?string $customer) {}

                        public function handle(ActionContext $context): array
                        {
                            return [];
                        }

                        public function customerId(): ?string
                        {
                            return $this->customer;
                        }

                        public function effect(): Effect
                        {
                            return Effect::Internal;
                        }

                        public function targets(): array
                        {
                            return $this->customer === null ? [] : [new Target(Person::ref($this->customer), Relation::Subject)];
                        }
                    }
                : new class($customer) implements Action, ConcernsCustomer, HasTargets, InAppointmentsArea
                {
                    public function __construct(private ?string $customer) {}

                    public function handle(ActionContext $context): array
                    {
                        return [];
                    }

                    public function customerId(): ?string
                    {
                        return $this->customer;
                    }

                    public function effect(): Effect
                    {
                        return Effect::Internal;
                    }

                    public function targets(): array
                    {
                        return $this->customer === null ? [] : [new Target(Person::ref($this->customer), Relation::Subject)];
                    }
                }];
            }
        };
        app()->instance('test.area_step', $command);
        app()->tag(['test.area_step'], ProposalsServiceProvider::COMMANDS);
        foreach ([DeferredCommands::class, ProposalTypes::class] as $registry) {
            app()->forgetInstance($registry);
        }
    }

    /**
     * Karty v oblasti `$area` (o zákazníkovi `$customer`, jinak bez zákazníka), které řemeslník postupně vyřídil podle
     * `$decisions` (`approve`, `decline`), od nejstarší; vrátí jejich adresy.
     *
     * @param  list<string>  $decisions
     * @return list<string>
     */
    public static function decided(Company $company, string $userId, string $room, string $area, array $decisions, ?string $customer = null): array
    {
        $refs = [];
        foreach ($decisions as $decision) {
            $card = self::raised($company, $room, $area, $customer);
            Proposals::answer($company, $userId, $card, ['decision' => $decision]);
            Turns::drainEvents();
            $refs[] = "proposals/{$card}";
        }

        return $refs;
    }

    /** Čekající karta v oblasti `$area`; vrátí její ID. */
    public static function raised(Company $company, string $room, string $area, ?string $customer = null): string
    {
        $card = Proposals::id(Proposals::raise($company, 'approval', ['text' => 'Udělat to?', 'command' => ['type' => 'test_area_step', 'input' => ['area' => $area, ...($customer === null ? [] : ['customer' => $customer])]]], $room));
        Turns::drainEvents();

        return $card;
    }
}
