<?php

namespace App\Domain\Proposals\CardLines\Replacement;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\ReplaceEditedCard;
use App\Domain\Proposals\CardLines\CardLineEditor;
use App\Domain\Proposals\CardLines\RevisedCard;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\ApprovalPayload;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Withdrawals\CardEdit\CardEditWithdrawal;
use LogicException;

/**
 * Nahrazení čekající karty po zápisu položek z karty ({@see CardLineEditor}): jedno místo pro všechny moduly (faktura
 * #1490, nabídka #1536). Karta se stáhne s důvodem „nahrazená úpravou řemeslníka“ ({@see CardEditWithdrawal}, #2055)
 * a nad novou verzí vznikne nástupce na stejném subjektu ({@see ReplaceEditedCard}); původní souhlas propadne.
 * Když nástupci něco brání (fakturu nejde vystavit, nabídku poslat), karta se jen stáhne a výsledek nese důvody;
 * položky zůstanou zapsané. Pravidlo je jedno pro všechny doklady ({@see self::settle()}), moduly dodají jen důvody.
 * Kartu stahuje a zakládá parťák za řemeslníka jako v rozhovoru (stáhnout návrh smí jen parťák). Neúspěch kroku
 * vyhodí, ať se s ním vrátí i zápis položek (modul běží v jedné transakci).
 */
final readonly class CardReplacement
{
    public function __construct(private Actions $actions) {}

    /**
     * Verze agregátu z výsledku zápisu položek `$written`, ne z agregátu: opakování po zásahu mezi pokusy vrátí verzi
     * i kartu téhož pokusu.
     */
    public static function version(Result $written): int
    {
        $version = $written->data['version'] ?? null;

        return is_int($version) ? $version : throw new LogicException('Zápis položek nevrátil verzi.');
    }

    /**
     * Karta `$card` po zápisu položek akcí `$action` do verze `$version`: když nástupci brání `$blockers`, jen se
     * stáhne a výsledek nese důvody; jinak ji nahradí karta schválení s textem `$text` a příkazem `$call` na stejném
     * subjektu. Kartu, kterou by příkaz odmítl, založení odmítne stejným ověřením příkazu jako v rozhovoru.
     *
     * @param  list<array{code: string, reason: string}>  $blockers
     *
     * @throws Rejection neúspěch stažení nebo založení, ať se zápis položek vrátí
     */
    public function settle(Actor $tradesman, Proposal $card, ExpectsVersion $action, int $version, array $blockers, string $text, CommandCall $call, string $idempotencyKey): RevisedCard
    {
        if ($blockers !== []) {
            self::assertOk($this->actions->run(self::assistant($tradesman), new ReplaceEditedCard($card->id, CardEditWithdrawal::of($blockers)), "{$idempotencyKey}:withdraws:{$card->id}"));

            return RevisedCard::revised($action, $version, null, $blockers);
        }
        $raise = new RaiseProposal(ApprovalType::NAME, $card->subject_type, $card->subject_id, ApprovalPayload::of($text, $call), "{$idempotencyKey}:card", about: About::card());
        $raised = $this->actions->run(self::assistant($tradesman), new ReplaceEditedCard($card->id, CardEditWithdrawal::of([]), $raise), $raise->idempotencyKey);
        self::assertOk($raised);
        $proposalId = $raised->data['proposal_id'] ?? null;

        return RevisedCard::revised($action, $version, is_string($proposalId) ? $proposalId : throw new LogicException('Založení karty nevrátilo její ID.'));
    }

    private static function assistant(Actor $tradesman): Actor
    {
        return Actor::assistantFor((string) $tradesman->companyId, (string) $tradesman->id);
    }

    /** @throws Rejection neúspěch kroku po zápisu položek, ať se zápis vrátí */
    private static function assertOk(Result $result): void
    {
        if (! $result->ok()) {
            throw new Rejection($result->rejectionCode($result->outcome->value), (string) $result->reason);
        }
    }
}
