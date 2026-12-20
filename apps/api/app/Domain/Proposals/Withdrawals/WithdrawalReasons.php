<?php

namespace App\Domain\Proposals\Withdrawals;

use App\Domain\Proposals\Proposal;
use App\Support\Registry\NamedRegistry;

/**
 * Registr důvodů stažení karty ({@see WithdrawalReason}) pod tagem {@see self::TAG}. Stažení s důvodem
 * ({@see Proposal::$withdrawal}) dostane v rozhovoru toho, za koho se stáhlo, záznam výsledku karty od systému, který
 * tah nespouští (`ProposalEntries`), a výtah výsledku nese fakta druhu (`CardOutcomes`); nástupce takové karty nese,
 * proč a kdo ji nahradil ({@see self::replacementOf()}). Stažení parťákem bez jiného důvodu má důvod „stáhl systém“
 * (`System\SystemWithdrawal`, #1717 A3). Stažení člověkem (zrušení řemeslníkem) nebo s důvodem, který registr nezná,
 * nic z toho nemá.
 *
 * @extends NamedRegistry<WithdrawalReason>
 */
final class WithdrawalReasons extends NamedRegistry
{
    /** Tag modulů registru v kontejneru. */
    public const string TAG = 'proposals.withdrawal_reasons';

    /** Komu patří záznam o stažení karty `$card` v rozhovoru: za koho se stáhla; `null` bez známého důvodu nebo za nikoho. */
    public function recipientOf(Proposal $card): ?string
    {
        $withdrawal = $card->withdrawal;

        return $withdrawal === null || ! isset($withdrawal['for']) || $this->find($withdrawal['reason']) === null ? null : strtolower($withdrawal['for']);
    }

    /**
     * Fakta výsledku stažené karty `$card` od modulu jejího důvodu; bez známého důvodu nic.
     *
     * @return array<string, mixed>
     */
    public function factsOf(Proposal $card): array
    {
        return $this->reasonOf($card)?->facts($card, $card->withdrawal['facts'] ?? []) ?? [];
    }

    /**
     * Fakta nástupce o nahrazení předchůdce `$predecessor`: proč (`reason`, jméno důvodu) a kdo (`by`) od modulu důvodu,
     * který nahrazení popisuje ({@see ReplacementReason}); jinak nic.
     *
     * @return array<string, mixed>
     */
    public function replacementOf(Proposal $predecessor): array
    {
        $reason = $this->reasonOf($predecessor);

        return $reason instanceof ReplacementReason ? ['reason' => $reason->name(), ...$reason->replacement($predecessor)] : [];
    }

    private function reasonOf(Proposal $card): ?WithdrawalReason
    {
        return $card->withdrawal === null ? null : $this->find($card->withdrawal['reason']);
    }

    protected function kind(): string
    {
        return 'Důvod stažení karty';
    }

    protected function type(): string
    {
        return WithdrawalReason::class;
    }
}
