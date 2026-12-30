<?php

namespace App\Domain\Proposals\Allowances;

use App\Domain\Actions\Action;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Commands\ActsUnderAgreement;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Commands\OffersAutonomy;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\TypeAuthorization;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * O jakou oblast samostatnosti a o kterého zákazníka na kartě po dané odpovědi jde. Jediné místo, které to z karty čte
 * (review #2256, S1): schválení karty dohodou ({@see AnswerCardByAgreement}) bere akce, „příště se neptat“
 * ({@see CardAllowances}) oblast a zákazníka. Rozhodují akce, které by karta provedla, nikdy místnost, kde čeká: karta
 * o jednom zákazníkovi může čekat v místnosti jiného. Vyřízení se jen spočítá na kopii karty, uložená se nemění.
 */
final readonly class CardConcern
{
    /** @param list<Action> $actions akce karty; prázdné = úkon míří na zákazníka karty (zpráva do její místnosti) */
    private function __construct(public string $area, public ?string $topic, private array $actions) {}

    /**
     * Oblast karty po odpovědi `$answer`; `null`, když po ní karta příkaz s jedinou oblastí neprovede, nebo se na ni Bára
     * ptá i s dohodou ({@see CommandCall::$askedDespiteAgreement}).
     *
     * @param  array<string, mixed>  $answer  přijatá odpověď ve tvaru, jak by se uložila
     *
     * @throws Rejection
     */
    public static function of(Proposal $proposal, array $answer): ?self
    {
        [$command, $call] = self::settled($proposal, $answer);
        if ($command instanceof OffersAutonomy && $call !== null) {
            $offered = $command->offeredAutonomy($call->input);

            return $offered === null ? null : new self($offered['area'], $offered['topic'], $offered['action'] === null ? [] : [$offered['action']]);
        }

        return self::ofActions(self::actionsOf($command, $call));
    }

    /**
     * Oblast a zákazníci akcí, o kterých rozhoduje dohoda; `null` bez akcí a u akcí víc oblastí nebo bez oblasti.
     *
     * @param  list<Action>  $actions
     */
    public static function ofActions(array $actions): ?self
    {
        $areas = array_unique(array_map(fn (Action $action): ?string => app(ActionAreas::class)->of($action::class)?->name(), $actions));
        $area = count($areas) === 1 ? reset($areas) : null;

        return $area === null ? null : new self($area, null, $actions);
    }

    /**
     * Akce, které by karta po odpovědi `$answer` provedla a o kterých rozhoduje dohoda; `[]`, když po ní karta žádný
     * příkaz hlásící se k dohodě ({@see GrantedByAgreement}) neprovede, nebo se na ni Bára ptá i s dohodou.
     *
     * @param  array<string, mixed>  $answer  přijatá odpověď ve tvaru, jak by se uložila
     * @return list<Action>
     *
     * @throws Rejection
     */
    public static function grantedActions(Proposal $proposal, array $answer): array
    {
        [$command, $call] = self::settled($proposal, $answer);

        return self::actionsOf($command, $call);
    }

    /**
     * Dozvěděl by se zákazník včas o úkonu, který by karta po odpovědi `$answer` dohodou provedla ({@see CustomerInformed})?
     *
     * @param  array<string, mixed>  $answer  přijatá odpověď ve tvaru, jak by se uložila
     *
     * @throws Rejection
     */
    public static function customerInformed(Proposal $proposal, array $answer): bool
    {
        [, $call] = self::settled($proposal, $answer);

        return $call === null || app(CustomerInformed::class)->inTime($call);
    }

    /** @return list<Action> */
    private static function actionsOf(?DeferredCommand $command, ?CommandCall $call): array
    {
        return $command instanceof GrantedByAgreement && $call !== null ? $command->grantedActions($call->input) : [];
    }

    /**
     * Zákazníci akcí karty, každý jednou; akce, která zákazníka nemá nebo nedeklaruje, je `null`. Úkon bez akce míří na
     * zákazníka karty `$ofCard`.
     *
     * @return non-empty-list<string|null>
     *
     * @throws ModelNotFoundException úkon nad agregátem, který ve firmě není
     */
    public function customers(?string $ofCard): array
    {
        return $this->actions === [] ? [$ofCard] : array_values(array_unique(
            array_map(fn (Action $action): ?string => $action instanceof ConcernsCustomer ? $action->customerId() : null, $this->actions),
        ));
    }

    /**
     * Úkony, o kterých by po odpovědi `$answer` rozhodovaly dohody ({@see ActsUnderAgreement}, jinak akce karty); `[]`, když
     * karta žádný nemá nebo se na ni Bára ptá i s dohodou, `null`, když některý z dohody povolení dostat nemůže.
     *
     * @param  array<string, mixed>  $answer  přijatá odpověď ve tvaru, jak by se uložila
     * @return list<Act>|null
     *
     * @throws Rejection
     * @throws ModelNotFoundException úkon nad agregátem, který ve firmě není
     */
    public static function acts(Proposal $proposal, array $answer): ?array
    {
        [$command, $call] = self::settled($proposal, $answer);
        if ($command instanceof ActsUnderAgreement && $call !== null) {
            return $command->acts($call->input, $proposal);
        }
        $offered = $command instanceof OffersAutonomy && $call !== null ? $command->offeredAutonomy($call->input) : null;
        $types = app(TypeAuthorization::class);
        $acts = ($offered['action'] ?? null) === null
            ? array_map(fn (Action $action): ?Act => $types->actOf($action), self::actionsOf($command, $call))
            : [$types->actOf($offered['action'], $offered['area'])];

        return in_array(null, $acts, true) ? null : $acts;
    }

    /**
     * Příkaz, který by karta po odpovědi provedla, a jeho volání; nic u karty, na kterou se Bára ptá i s dohodou
     * ({@see CommandCall::$askedDespiteAgreement}): dohoda ji nevyřídí, nenabídne se na ní ani se z ní nedokládá.
     *
     * @param  array<string, mixed>  $answer
     * @return array{DeferredCommand|null, CommandCall|null}
     *
     * @throws Rejection
     */
    private static function settled(Proposal $proposal, array $answer): array
    {
        $probe = clone $proposal;
        $probe->answer = $answer;
        $call = app(ProposalTypes::class)->get($proposal->type)->settle($probe)->command;

        return $call === null || $call->askedDespiteAgreement ? [null, null] : [app(DeferredCommands::class)->find($call->name), $call];
    }
}
