<?php

namespace App\Domain\Proposals\Commands\AgreeRules;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\AgreeRule\AgreementInput;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\AgreeRules;
use App\Domain\Rules\Actions\AgreeSignedRule;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\Preview\CrossingDecision;
use App\Support\Memo\ScopedMemo;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

/** Dohody ze vstupu karty: náhled, podpis a zápis má karta s jednou dohodou i s víc stejné ({@see AgreeRules}). */
final readonly class AgreementsOnCard
{
    public function __construct(private Actions $actions) {}

    /**
     * Ve výpisu karet jednou pro všechny otázky na tutéž kartu ({@see ScopedMemo}).
     *
     * @param  non-empty-list<array<string, mixed>>  $parts
     * @param  list<int>|null  $chosen
     * @param  list<CrossingDecision>  $decisions
     *
     * @throws Rejection|ModelNotFoundException
     */
    public function preview(array $parts, ?array $chosen = null, array $decisions = []): AgreementPreview
    {
        return ScopedMemo::remember(
            self::class.':'.CompanyContext::active().':'.hash('xxh128', serialize([$parts, $chosen, $decisions])),
            fn (): AgreementPreview => AgreementPreview::of(array_map(fn (array $part): AgreeRule => AgreementInput::rule($part), $parts), $chosen, $decisions),
        );
    }

    /**
     * Totéž při vzniku karty: člověk nebo zakázka mimo firmu je odmítnutí, se kterým navrhovatel poradí.
     *
     * @param  non-empty-list<array<string, mixed>>  $parts
     *
     * @throws Rejection
     */
    public function proposed(array $parts): AgreementPreview
    {
        try {
            return $this->preview($parts);
        } catch (ModelNotFoundException) {
            throw new Rejection(AgreeRuleCommand::SCOPE_NOT_FOUND, 'Pro koho dohoda platí, ve firmě není; pošli ID člověka nebo zakázky z výsledku jiného nástroje.');
        }
    }

    /**
     * Stačí jedna dohoda, která podpis chce. Vstup, který dohody nedá, ho chce taky (fail-closed); návrh z něj stejně nevznikne.
     *
     * @param  list<array<string, mixed>>  $parts
     */
    public function requiresSignature(array $parts): bool
    {
        try {
            return $parts === [] || array_any($parts, fn (array $part): bool => AgreementInput::rule($part)->needsSignature());
        } catch (Rejection) {
            return true;
        }
    }

    /**
     * Zápis po souhlasu. Karta, jejíž odpověď o dohodách nic neříká (volba rozsahu na kartě `learning`), nese jedinou dohodu a zapíše
     * ji {@see AgreeRule}: nahradit nebo ukončit smí jen to, co karta řekla.
     *
     * @param  non-empty-list<array<string, mixed>>  $parts
     */
    public function agree(Actor $actor, ApprovedCommand $command, array $parts): Result
    {
        try {
            $answer = AgreementsAnswer::of($command->answer);
        } catch (Rejection $rejection) {
            throw new LogicException('Uloženou odpověď ověřilo schválení, přečíst musí jít.', previous: $rejection);
        }
        $rules = array_map(fn (array $part): AgreeRule => AgreementInput::rule($part, $command->proposalId), $parts);
        $agree = count($rules) === 1 && AgreementsAnswer::fields($command->answer) === [] ? $rules[0] : new AgreeRules($rules, $answer->chosen, $answer->decisions, (string) $answer->basis);

        return $this->actions->run($actor, $command->signature === null ? $agree : AgreeSignedRule::fromApproved($command, $agree), $command->idempotencyKey, $command->signature);
    }
}
