<?php

namespace App\Domain\Proposals\Commands\Chain;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ActsUnderAgreement;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CarriesMessageText;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\CommandSignature;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Commands\InformsCustomer;
use App\Domain\Proposals\Commands\OffersAutonomy;
use App\Domain\Proposals\Commands\StepwiseCommand;
use App\Domain\Proposals\Execution\ProposalExecutor;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Registry\Named;
use Carbon\CarbonImmutable;
use Closure;
use LogicException;

/**
 * Řetěz kroků schválení (#352, rozhodnutí orchestrátora 22. 11. 2026, D7): `{"steps": [{"type": …, "input": {…}}, …]}`,
 * dva odložené příkazy z registru v pořadí, ve kterém se po souhlasu provedou. Řemeslník schvaluje celý řetěz
 * a exekutor ({@see ProposalExecutor}) provede kroky po jednom, každý ve vlastní transakci. Na prvním selhání
 * skončí: dřívější kroky platí a návrh je `failed`. Pořadí volí ten, kdo kartu skládá, tak, aby selhání
 * pozdějšího kroku nikoho nenechalo hůř, než byl.
 *
 * Krok příkazu je běžný odložený příkaz: zvolí si aktéra a provede se svou akcí. Řetěz přijme jen krok, který se
 * k tomu sám hlásí ({@see ChainableCommand}) a nemá jinou schopnost než {@see self::SUPPORTED} (fail-closed, review
 * #1319 S1): schválení se na schopnosti příkazu (složený text, „Ráno v …“, odpověď na zprávu zákazníka, fakta
 * selhání, vnitřní příkaz) ptá jen řetězu, takže krok s nimi by je ztratil. Krok s podpisem zařízení se nepřijme
 * (podpis patří k celému návrhu, ne ke kroku); řetěz v řetězu se nepřihlásí. Akce, o kterých rozhoduje dohoda, když
 * kartu schvaluje místo řemeslníka ({@see GrantedByAgreement}, #1613 část C), jsou akce jeho kroků, které se k tomu hlásí.
 * Stejně sečte, co a do kdy se má zákazník dozvědět ({@see InformsCustomer}, #2549).
 * Znění zprávy zákazníkovi ({@see CarriesMessageText}, #1978) je znění prvního kroku, který zprávu nese.
 */
final readonly class ChainCommand implements CarriesMessageText, GrantedByAgreement, InformsCustomer, StepwiseCommand
{
    public const string NAME = 'chain';

    public const int STEPS = 2;

    /**
     * Schopnosti, které krok příkazu mít smí: jen ty, které řetěz nese. Na každou jinou (i popis druhu nebo slova
     * rozhodnutí) se schválení ptá jen řetězu, takže by se u kroku ztratila. Výjimka je „příště se neptat“ kroku
     * ({@see OffersAutonomy}, #488) a úkony, kterými krok vysvětluje střet dohod ({@see ActsUnderAgreement}, #2537): obojí
     * řetěz bere jen podle akcí, o kterých rozhoduje dohoda.
     */
    public const array SUPPORTED = [Named::class, DeferredCommand::class, ChainableCommand::class, GrantedByAgreement::class, InformsCustomer::class, CarriesMessageText::class, OffersAutonomy::class, ActsUnderAgreement::class];

    private const string CODE = 'invalid_payload';

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['steps'], [], self::CODE);
        $steps = $input['steps'];
        if (! is_array($steps) || ! array_is_list($steps) || count($steps) !== self::STEPS) {
            throw new Rejection(self::CODE, 'Řetěz má právě '.self::STEPS.' kroky.');
        }
        foreach ($steps as $step) {
            $call = self::call($step);
            // Registr se čte až tady: řetěz je sám v registru příkazů.
            $command = app(DeferredCommands::class)->find($call->name)
                ?? throw new Rejection(self::CODE, "Odložený příkaz {$call->name} neexistuje.");
            self::accepts($command, $call->input);
            $command->validate($call->input, $subject);
        }
    }

    public function steps(array $input): array
    {
        /** @var non-empty-list<mixed> $steps ověřený vstup */
        $steps = $input['steps'];

        return array_map(function (mixed $step): CommandCall {
            try {
                return self::call($step);
            } catch (Rejection $rejection) {
                throw new LogicException("Krok řetězu neprošel ověřením při vzniku návrhu: {$rejection->getMessage()}", previous: $rejection);
            }
        }, $steps);
    }

    public function grantedActions(array $input): array
    {
        // Registr se čte až tady: řetěz je sám v registru příkazů.
        $commands = app(DeferredCommands::class);
        $actions = [];
        foreach ($this->steps($input) as $step) {
            $command = $commands->get($step->name);
            if ($command instanceof GrantedByAgreement) {
                $actions = [...$actions, ...$command->grantedActions($step->input)];
            }
        }

        return $actions;
    }

    public function messageWindows(array $input): array
    {
        return $this->ofSteps($input, fn (InformsCustomer $command, array $step): array => $command->messageWindows($step));
    }

    public function mustKnowBy(array $input): array
    {
        return $this->ofSteps($input, fn (InformsCustomer $command, array $step): array => $command->mustKnowBy($step));
    }

    /**
     * @template T of string|CarbonImmutable
     *
     * @param  array<string, mixed>  $input
     * @param  Closure(InformsCustomer, array<string, mixed>): list<T>  $of
     * @return list<T>
     *
     * @param-immediately-invoked-callable $of
     */
    private function ofSteps(array $input, Closure $of): array
    {
        // Registr se čte až tady: řetěz je sám v registru příkazů.
        $commands = app(DeferredCommands::class);
        $all = [];
        foreach ($this->steps($input) as $step) {
            $command = $commands->get($step->name);
            $all = [...$all, ...($command instanceof InformsCustomer ? $of($command, $step->input) : [])];
        }

        return $all;
    }

    /** Uložený obsah, který dnešní tvar nepřečte, složku neshodí: krok, který ověřením neprojde, znění nedá. */
    public function messageText(array $input): ?string
    {
        // Registr se čte až tady: řetěz je sám v registru příkazů.
        $commands = app(DeferredCommands::class);
        foreach (is_array($input['steps'] ?? null) ? $input['steps'] : [] as $step) {
            try {
                $call = self::call($step);
            } catch (Rejection) {
                continue;
            }
            $command = $commands->find($call->name);
            if ($command instanceof CarriesMessageText) {
                return $command->messageText($call->input);
            }
        }

        return null;
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    /** Řetěz za nikoho neběží: aktéra volí každý krok sám. */
    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::system($command->companyId);
    }

    /** Řetěz se sám neprovádí, kroky provádí exekutor po jednom; přímé provedení se odmítne (fail-closed). */
    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return new Result(Outcome::Rejected, null, ['code' => 'stepwise_command'], 'Řetěz provádí exekutor po krocích.');
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection
     */
    private static function accepts(DeferredCommand $command, array $input): void
    {
        $unsupported = array_diff(array_values(class_implements($command)), self::SUPPORTED);
        if (! $command instanceof ChainableCommand || $unsupported !== []) {
            throw new Rejection(self::CODE, "Příkaz {$command->name()} krokem řetězu být nemůže.");
        }
        if (CommandSignature::required($command, $input)) {
            throw new Rejection(self::CODE, "Příkaz {$command->name()} se potvrzuje zvlášť, krokem řetězu být nemůže.");
        }
    }

    /** @throws Rejection */
    private static function call(mixed $step): CommandCall
    {
        /** @var array<string, mixed> $fields */
        $fields = is_array($step) ? $step : [];
        PayloadFields::only($fields, ['type', 'input'], [], self::CODE);

        return new CommandCall(PayloadFields::text($fields, 'type', self::CODE), PayloadFields::object($fields, 'input', self::CODE));
    }
}
