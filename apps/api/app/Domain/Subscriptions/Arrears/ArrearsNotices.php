<?php

namespace App\Domain\Subscriptions\Arrears;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\EntryIds;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\SpendingCap\ReducedMode\ReducedModeInEffect;
use App\Domain\Subscriptions\Subscription;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use App\Support\Time\SpokenTime;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Co Bára řekne o nezaplaceném předplatném každému aktivnímu členovi firmy do rozhovoru (#320, příběh 150):
 * že platba neprošla a co se kdy stane, že splatnost uplynula, že úsporný režim začal a že skončil. Každou
 * větu nejvýš jednou na člena a nezaplacení: ID záznamu je z nich odvozené.
 *
 * TODO(#322): se skutečným poskytovatelem říct i kde zaplatit; dnes odkaz na zaplacení neexistuje.
 */
final readonly class ArrearsNotices
{
    /** Důvod úsporného režimu, do kterého firmu převede nezaplacené předplatné. */
    public const string REASON = PaymentFailedReason::NAME;

    public function __construct(private Conversation $conversation, private ReducedModeInEffect $reducedMode) {}

    /** Připíše větu, která pro firmu dnes platí; bez nezaplaceného předplatného nebo po ruční výjimce nic. */
    public function remind(string $companyId): void
    {
        CompanyContext::run($companyId, function () use ($companyId): void {
            $company = Company::current();
            $subscription = Subscription::query()->sole();
            $arrears = Arrears::of($subscription, $company->timezone);
            if ($arrears === null) {
                return;
            }
            $dueOn = SpokenTime::date($arrears->dueOn);
            $from = SpokenTime::date($arrears->restrictedFrom);
            $notice = match (true) {
                $company->mode_reason === self::REASON => ['restricted', fn (TradesmanAddress $address) => "Předplatné není zaplacené, takže zákazníkům teď jen potvrdím příjem zpráv a předám {$address->pick('ti', 'vám')} je. Domluvené termíny platí dál. Jakmile platba přijde, pojedu zase naplno."],
                // Lhůta uplynula a firma v úsporném režimu není: provozovatel jí dal výjimku.
                $arrears->restricted($company->today()) => null,
                $arrears->overdue($company->today()) => ['overdue', fn (TradesmanAddress $address) => "Předplatné pořád není zaplacené, i když mělo být do {$dueOn}. Když platba nepřijde, od {$from} budu zákazníkům jen potvrzovat příjem zpráv a předávat {$address->pick('ti', 'vám')} je. Domluvené termíny platí dál."],
                default => ['failed', fn (TradesmanAddress $address) => "Platba předplatného neprošla. {$address->pick('Zaplať', 'Zaplaťte')} předplatné prosím do {$dueOn}. Když platba nepřijde, od {$from} budu zákazníkům jen potvrzovat příjem zpráv a předávat {$address->pick('ti', 'vám')} je. Domluvené termíny platí dál."],
            };
            if ($notice !== null) {
                $this->tell($companyId, "{$notice[0]}:{$arrears->key($subscription->id)}", $notice[1]);
            }
        });
    }

    /** Věta po platbě `$paymentKey`, která firmu vrátila; ne, když ji v úsporném režimu dál drží strop útraty. */
    public function restored(string $companyId, string $paymentKey): void
    {
        if ($this->reducedMode->for($companyId)) {
            return;
        }
        CompanyContext::run($companyId, fn () => $this->tell($companyId, "restored:{$paymentKey}", fn (TradesmanAddress $address) => "Platba předplatného přišla, {$address->pick('díky', 'děkuji')}. Zákazníkům zase odpovídám naplno."));
    }

    /** @param  Closure(TradesmanAddress): string  $text */
    private function tell(string $companyId, string $key, Closure $text): void
    {
        foreach (Membership::activeUserIds() as $userId) {
            $entry = new AppendEntry(
                EntryIds::derived("subscription_notice:{$key}:{$userId}"), $userId, TextAssistantKind::NAME,
                ['text' => $text(Membership::addressOf($userId) ?? TradesmanAddress::Informal)],
            );
            try {
                $result = UserContext::run($userId, fn () => $this->conversation->append(Actor::system($companyId), $entry));
                $refused = $result->ok() ? null : $result->reason;
            } catch (Rejection $rejection) {
                // Větu už člen má, jen se mezitím změnilo jeho oslovení.
                $refused = $rejection->reasonCode === 'entry_id_taken' ? null : $rejection->getMessage();
            }
            if ($refused !== null) {
                Log::error('Upozornění na nezaplacené předplatné nejde připsat do rozhovoru.', ['company_id' => $companyId, 'user_id' => $userId, 'reason' => $refused]);
            }
        }
    }
}
