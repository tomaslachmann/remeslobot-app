<?php

namespace App\Domain\Subscriptions\Arrears;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Conversation\MemberEntries;
use App\Domain\Subscriptions\Actions\RecordArrearsNotice;
use App\Domain\Subscriptions\Actions\RecordPeriodPayment;
use App\Domain\Subscriptions\Arrears\Notices\ArrearsNoticeKinds;
use App\Domain\Subscriptions\Arrears\Notices\NoticeOccasion;
use App\Domain\Subscriptions\Subscription;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Co Bára řekne o nezaplaceném předplatném (#320, příběh 150) a o konci zkušebního období (#316) každému aktivnímu členovi firmy do rozhovoru;
 * věty jsou moduly v registru {@see ArrearsNoticeKinds}. Každou nejvýš jednou na člena a lhůty nebo konec zkušebního období, po platbě jednu na platbu.
 *
 * TODO(#322): se skutečným poskytovatelem říct i kde zaplatit; dnes odkaz na zaplacení neexistuje. Lhůty
 * ({@see Arrears}) zároveň přidat do nástroje `get_account_overview`: na „do kdy mám zaplatit?“ má Bára zatím jen
 * svou větu v rozhovoru.
 */
final readonly class ArrearsNotices
{
    /** Důvod úsporného režimu, do kterého firmu převede nezaplacené předplatné. */
    public const string REASON = PaymentFailedReason::NAME;

    public function __construct(private Actions $actions, private MemberEntries $entries, private ArrearsNoticeKinds $kinds) {}

    /**
     * Připíše větu, která pro firmu dnes platí; bez nezaplaceného předplatného nebo po ruční výjimce nic.
     *
     * První upozornění spustí lhůty ({@see RecordArrearsNotice}) v téže transakci, ve které se zapíše: když ho nemá
     * ani jeden člen, výjimka vrátí obojí a zkusí to další běh. Firmu bez aktivního člena není kdo upozornit.
     */
    public function remind(string $companyId): void
    {
        CompanyContext::run($companyId, function () use ($companyId): void {
            if (Membership::activeUserIds() === []) {
                return;
            }
            // Akci jen když má co změnit: jinak by každý hodinový běh zapsal prázdný záznam příkazu.
            $subscription = Subscription::query()->sole();
            $starting = Arrears::awaitsNotice($subscription, CarbonImmutable::now());
            if ($starting) {
                $started = $this->actions->run(Actor::system($companyId), new RecordArrearsNotice($subscription->id));
                if (! $started->ok()) {
                    throw new RuntimeException("Firmě {$companyId} nejde spustit lhůty neprošlé platby: {$started->reason}");
                }
                $starting = $started->data['notified'] === true;
            }
            $arrears = Arrears::of(Subscription::query()->sole(), Company::current()->timezone);
            if ($arrears !== null && ! $this->tell(NoticeOccasion::Unpaid, $arrears->key(), $arrears) && $starting) {
                throw new RuntimeException("Upozornění na neprošlou platbu nedostal nikdo z firmy {$companyId}; lhůty nezačaly.");
            }
        });
    }

    /**
     * Věta po platbě `$paymentKey`, u které {@see RecordPeriodPayment} zapsal, že je co říct. Klíč věty nenese její jméno:
     * opakovaný webhook po změně stavu firmy nepřipíše druhou, jinou.
     */
    public function paid(string $companyId, string $paymentKey): void
    {
        CompanyContext::run($companyId, fn () => $this->tell(NoticeOccasion::Paid, $paymentKey));
    }

    /** Věta po převodu firmy kvůli jednomu konci zkušebního období `$trialKey`; volá se v transakci převodu. Souběžný běh ji nezdvojí. */
    public function trialEnded(string $companyId, string $trialKey): void
    {
        CompanyContext::run($companyId, fn () => $this->tell(NoticeOccasion::TrialEnded, $trialKey));
    }

    /** Řekne větu, která k příležitosti teď platí; vrátí, jestli ji má aspoň jeden člen. */
    private function tell(NoticeOccasion $occasion, string $key, ?Arrears $arrears = null): bool
    {
        $company = Company::current();
        $told = false;
        foreach ($this->kinds->all() as $notice) {
            $sentence = $notice->occasion() === $occasion ? $notice->sentence($company, $arrears) : null;
            if ($sentence !== null) {
                $slot = $occasion === NoticeOccasion::Paid ? 'paid' : $notice->name();
                $told = $this->entries->append(
                    "subscription_notice:{$slot}:{$company->id}:{$key}", TextAssistantKind::NAME,
                    fn (string $userId) => ['text' => $sentence(Membership::addressOf($userId) ?? TradesmanAddress::Informal)],
                    ['subscription_notice' => $notice->name(), 'company_id' => $company->id],
                ) || $told;
            }
        }

        return $told;
    }
}
