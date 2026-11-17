<?php

namespace App\Domain\Company\SpendingCaps;

use App\Domain\Actions\Actor;
use App\Domain\Ai\Spending\ExchangeRateMissing;
use App\Domain\Ai\Spending\MonthlySpend;
use App\Domain\Ai\Spending\SpendWatch;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\EntryIds;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;

/**
 * Hlídání hranic útraty firmy po zápisu útraty (#1120, návrh §1.6). Útrata za kalendářní měsíc
 * v pásmu firmy je táž jako u stavu stropu ({@see MonthlySpend}); každá dosažená hranice
 * ({@see SpendThresholds}) udělá svou reakci a pak oznámí firmě jednou větou do rozhovoru každého
 * aktivního člena.
 *
 * Oznámení je jedno na hranici, člena, firmu a měsíc: ID záznamu je z nich odvozené, takže další
 * hlídání v témže měsíci nic nepřidá (vzor `LearnedWeekCommand`). Člen, který přibude později,
 * oznámení dostane po dalším placeném volání, dokud hranice platí.
 *
 * Bez kurzu ČNB je útrata neznámá: nic se neoznámí ani nepřepne, alarm už odeslal převod (#1117).
 */
final readonly class CompanySpendWatch implements SpendWatch
{
    public function __construct(
        private MonthlySpend $spend,
        private SpendThresholds $thresholds,
        private Conversation $conversation,
        private AssistantPersonas $personas,
    ) {}

    public function recorded(string $companyId): void
    {
        try {
            /** @var array{LocalDate, int} $spent */
            $spent = CompanyContext::run($companyId, function () use ($companyId): array {
                $today = Company::current()->today();

                return [$today->firstOfMonth(), $this->spend->hellers($companyId, $today)];
            });
        } catch (ExchangeRateMissing) {
            return;
        }
        [$month, $hellers] = $spent;

        foreach ($this->thresholds->reachedBy($hellers) as $threshold) {
            if ($threshold->reached($companyId, $month, $hellers)) {
                $this->notify($companyId, $threshold, $month);
            }
        }
    }

    private function notify(string $companyId, SpendThreshold $threshold, LocalDate $month): void
    {
        $text = $threshold->notice($this->personas->of($companyId));

        CompanyContext::run($companyId, function () use ($companyId, $threshold, $month, $text): void {
            foreach (Membership::activeUserIds() as $userId) {
                $entryId = EntryIds::derived("spend_notice:{$threshold->name()}:{$companyId}:{$userId}:{$month}");
                $this->conversation->appendFromEvent(
                    Actor::system($companyId),
                    new AppendEntry($entryId, $userId, TextAssistantKind::NAME, ['text' => $text]),
                    ['spend_threshold' => $threshold->name()],
                );
            }
        });
    }
}
