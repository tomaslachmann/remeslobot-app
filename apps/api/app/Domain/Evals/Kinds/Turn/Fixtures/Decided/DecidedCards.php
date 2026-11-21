<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Decided;

use App\Domain\Actions\Actor;
use App\Domain\Evals\Kinds\Turn\Background\BackgroundWork;
use App\Domain\Evals\Kinds\Turn\Fixtures\Waiting\ProposalSeeds;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Proposals\Proposals;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Karta, kterou řemeslník v seedu už rozhodl: vznikne nad místností případu ({@see ProposalSeeds::raiseInCaseRoom()}),
 * řemeslník z `fixtures.member` na ni odpoví stejnou cestou jako z telefonu ({@see Proposals::answer()}) a konzumenti
 * logu událostí hned provedou, co z odpovědi plyne (vyřízení exekutorem, paměť zahozeného druhu, podnět), jako by
 * mezi rozhodnutím a zamyšlením Báry běžela aplikace. Konzumenti přitom zpracují i starší události seedu (příchozí
 * zprávy, vznik karet), takže z nich vzniknou skutečné podněty.
 *
 * Zpráva, kterou schválená karta zařadila, se v seedu neodešle: během měřeného tahu čeká ve frontě (složka ji nese
 * jako `queued`) a odejde až po něm, s prací na pozadí běhu ({@see BackgroundWork::settle()}).
 */
final readonly class DecidedCards
{
    public function __construct(
        private ProposalSeeds $seeds,
        private Proposals $proposals,
        private BackgroundWork $background,
    ) {}

    /** Řemeslník, který v seedu rozhoduje; `$owner` je jméno seedu pro hlášku. */
    public function member(TurnWorld $world, string $owner): string
    {
        return $world->seeds->id('member', 0) ?? throw new RuntimeException("`{$owner}` potřebují řemeslníka z `fixtures.member`.");
    }

    /**
     * Založí kartu `$proposal`, odpoví na ni `$answer` a nechá odpověď provést. Vrátí ID návrhu.
     *
     * @param  array{type: string, payload: array<string, mixed>}  $proposal
     * @param  array<string, mixed>  $answer
     */
    public function decide(TurnWorld $world, array $proposal, array $answer, string $owner): string
    {
        $member = $this->member($world, $owner);
        $id = $this->seeds->raiseInCaseRoom($world, $proposal, $owner);
        $result = $this->proposals->answer(Actor::tradesman($world->companyId, $member), $id, $answer, 'eval:'.Str::uuid7());

        if (! $result->ok()) {
            throw new RuntimeException("Na kartu z `{$owner}` nešlo odpovědět: {$result->reason}");
        }
        $this->background->consume();

        return $id;
    }
}
