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
use RuntimeException;

/**
 * Oznámení o novém zařízení (#515, zakladatel 5. 11. 2026 v #275: „Oznámit a nechat zrušit“): uživatel
 * dostane do svého rozhovoru v každé své firmě oznámení (návrh `notice` nad jeho rozhovorem, vidí ho jen on)
 * a push na ostatní zařízení přes port {@see PushDevices}; nové zařízení push nedostane. Běží z fronty po
 * commitu přihlášení. Klíč idempotence je přihlášení (token), takže opakování jobu druhé oznámení nezaloží
 * a push se stejným `collapseKey` telefon sloučí. E-mail až s e-mailovým kanálem: TODO(#244).
 */
final class AnnounceNewDevice implements ShouldQueue
{
    use Queueable;

    /** Věta oznámení i pushe; odhlásit cizí zařízení jde v Účtu (#1632) nebo přes Báru (#1633). */
    public const string TEXT = 'K tvému účtu se přihlásilo nové zařízení. Jestli o něm nevíš, odhlas ho v Účtu v části Zařízení.';

    public const string TITLE = 'Nové zařízení';

    public function __construct(public string $userId, public string $deviceId, public string $tokenId) {}

    public function handle(Proposals $proposals, PushCategories $categories, PushDevices $devices): void
    {
        foreach (UserContext::run($this->userId, fn () => OwnMemberships::active()) as $membership) {
            $companyId = $membership['company_id'];
            $result = $proposals->raise(Actor::system($companyId), new RaiseProposal(
                NoticeType::NAME, ConversationSubject::NAME, $this->userId, ['text' => self::TEXT], 'new-device:'.$this->tokenId,
            ));
            $proposalId = $result->data['proposal_id'] ?? null;
            if (! $result->ok() || ! is_string($proposalId)) {
                throw new RuntimeException("Oznámení o novém zařízení nejde založit: {$result->reason}");
            }
            $open = $this->open($proposals, $companyId, $proposalId);
            if ($open !== null) {
                $category = $categories->get(NoticeType::NAME);
                $devices->send($this->userId, new PushMessage(
                    self::TITLE, $category->text($open), 'new-device:'.$this->tokenId, NoticeType::NAME, $category->actions($open),
                    ['proposal_id' => $proposalId, 'requires_signature' => '0'],
                ), except: $this->deviceId);
            }
        }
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
