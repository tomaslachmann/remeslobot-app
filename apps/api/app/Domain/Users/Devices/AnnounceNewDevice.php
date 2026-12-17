<?php

namespace App\Domain\Users\Devices;

use App\Domain\Actions\Actor;
use App\Domain\Company\OwnMemberships;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Push\Categories\PushCategories;
use App\Domain\Push\PushDevices;
use App\Domain\Push\PushMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Lang;
use RuntimeException;

/**
 * Oznámení o novém zařízení (#515, zakladatel 5. 11. 2026 v #275: „Oznámit a nechat zrušit“): uživatel
 * dostane do svého rozhovoru v každé své firmě oznámení (návrh `notice` nad jeho rozhovorem, vidí ho jen on)
 * a jednou za přihlášení push na ostatní zařízení přes port {@see PushDevices}; nové zařízení push nedostane.
 * Text nese platformu zařízení z přihlášení a její název z `lang/cs/devices.php`. Běží z fronty po commitu přihlášení. Klíč
 * idempotence je přihlášení (token), takže opakování jobu druhé oznámení nezaloží a push se stejným
 * `collapseKey` nese stejný obsah. E-mail až s e-mailovým kanálem: TODO(#244).
 */
final class AnnounceNewDevice implements ShouldQueue
{
    use Queueable;

    /** @param  string  $platform  platforma nového zařízení, jak ji poslalo přihlášení */
    public function __construct(public string $userId, public string $deviceId, public string $tokenId, public string $platform) {}

    public function handle(Proposals $proposals, PushCategories $categories, PushDevices $devices): void
    {
        $text = $this->text();
        $first = null;
        foreach (UserContext::run($this->userId, fn () => OwnMemberships::active()) as $membership) {
            $companyId = $membership['company_id'];
            $result = $proposals->raise(Actor::system($companyId), new RaiseProposal(
                NoticeType::NAME, ConversationSubject::NAME, $this->userId, ['text' => $text], 'new-device:'.$this->tokenId,
            ));
            $proposalId = $result->data['proposal_id'] ?? null;
            if (! $result->ok() || ! is_string($proposalId)) {
                throw new RuntimeException("Oznámení o novém zařízení nejde založit: {$result->reason}");
            }
            $first ??= $this->open($proposals, $companyId, $proposalId);
        }
        if ($first !== null) {
            $category = $categories->get(NoticeType::NAME);
            $devices->send($this->userId, new PushMessage(
                (string) __('devices.new_device.title'), $category->text($first), 'new-device:'.$this->tokenId, NoticeType::NAME,
                $category->actions($first), ['proposal_id' => $first->proposal->id, 'requires_signature' => '0'],
            ), except: $this->deviceId);
        }
    }

    /** Věta s platformou nového zařízení; platforma bez názvu je věta bez závorky. */
    private function text(): string
    {
        $key = 'devices.platforms.'.$this->platform;

        return $this->platform !== '' && Lang::has($key)
            ? (string) __('devices.new_device.text_with_platform', ['platform' => __($key)])
            : (string) __('devices.new_device.text');
    }

    /** Oznámení tak, jak ho vidí uživatel; vzaté na vědomí před odesláním push nechce. */
    private function open(Proposals $proposals, string $companyId, string $proposalId): ?OpenProposal
    {
        $waiting = CompanyContext::run($companyId, fn () => UserContext::run($this->userId, fn () => $proposals->waiting(listing: Listing::Everything)));
        foreach ($waiting as $open) {
            if ($open->proposal->id === $proposalId) {
                return $open;
            }
        }

        return null;
    }
}
