<?php

namespace App\Domain\Users\Devices;

use App\Domain\Actions\Actor;
use App\Domain\Company\OwnMemberships;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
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
use RuntimeException;

/**
 * Oznámení o novém zařízení (#515, zakladatel 5. 11. 2026 v #275: „Oznámit a nechat zrušit“): uživatel
 * dostane do svého rozhovoru v každé své firmě oznámení (návrh `notice` nad jeho rozhovorem, vidí ho jen on)
 * a jednou za přihlášení push na ostatní zařízení přes port {@see PushDevices} za první firmu, ve které má oznámení
 * povolená; nové zařízení push nedostane.
 * Text nese platformu zařízení z přihlášení a její název z `lang/cs/devices.php`. Běží z fronty po commitu přihlášení. Klíč
 * idempotence je přihlášení (token), takže opakování jobu druhé oznámení nezaloží a push se stejným
 * `collapseKey` nese stejný obsah.
 *
 * Jednou za přihlášení odejde i e-mail na adresu účtu ({@see NewDeviceEmail}, #244). E-mail sloučit nejde, proto
 * odchází jen z běhu, který aspoň jedno oznámení opravdu založil: opakování jobu, ve kterém jsou všechna oznámení už
 * založená, druhý e-mail nepošle. Job, který spadne mezi založením oznámení a e-mailem, ho tedy nepošle vůbec; raději
 * žádný než dva.
 */
final class AnnounceNewDevice implements ShouldQueue
{
    use Queueable;

    /** @param  string  $platform  platforma nového zařízení, jak ji poslalo přihlášení */
    public function __construct(public string $userId, public string $deviceId, public string $tokenId, public string $platform) {}

    public function handle(Proposals $proposals, PushCategories $categories, PushDevices $devices, NewDeviceEmail $email): void
    {
        $text = $this->text();
        $notices = [];
        $raised = false;
        foreach (UserContext::run($this->userId, fn () => OwnMemberships::active()) as $membership) {
            $companyId = $membership['company_id'];
            $result = $proposals->raise(Actor::system($companyId), new RaiseProposal(
                NoticeType::NAME, ConversationSubject::NAME, $this->userId, ['text' => $text], 'new-device:'.$this->tokenId, about: About::always(AlwaysAlert::AccountSecurity),
            ));
            $proposalId = $result->data['proposal_id'] ?? null;
            if (! $result->ok() || ! is_string($proposalId)) {
                throw new RuntimeException("Oznámení o novém zařízení nejde založit: {$result->reason}");
            }
            $raised = $raised || ! $result->replayed;
            $notice = $this->open($proposals, $companyId, $proposalId);
            if ($notice !== null) {
                $notices[$companyId] = $notice;
            }
        }
        if ($raised) {
            $email->send($this->userId, OwnDevices::platformName($this->platform));
        }
        $category = $categories->get(NoticeType::NAME);
        // TODO(#304): bez povolených oznámení nejde ani tohle bezpečnostní; o výjimce rozhodne zakladatel v návrhu dohod.
        foreach ($notices as $companyId => $notice) {
            $sent = $devices->send($companyId, $this->userId, new PushMessage(
                (string) __('devices.new_device.title'), $category->text($notice), 'new-device:'.$this->tokenId, NoticeType::NAME,
                $category->actions($notice), ['proposal_id' => $notice->proposal->id, 'requires_signature' => '0'],
            ), except: $this->deviceId);
            if ($sent !== []) {
                break;
            }
        }
    }

    /** Věta s platformou nového zařízení; platforma bez názvu je věta bez závorky. */
    private function text(): string
    {
        $platform = OwnDevices::platformName($this->platform);

        return $platform !== null
            ? (string) __('devices.new_device.text_with_platform', ['platform' => $platform])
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
