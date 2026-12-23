<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\UserAction;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Users\Deletion\AccountDeletion;
use App\Domain\Users\Deletion\AccountDeletionChanged;
use App\Domain\Users\Devices\OwnDevices;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Žádost o smazání účtu (#323, story #72): účet je od teď ke smazání, {@see AccountDeletion::GRACE_DAYS} dní ho jde
 * obnovit ({@see RestoreAccount}) a uživatel je odhlášený ze všech zařízení, i z toho, kterým žádost podepsal. Nic se
 * ještě nemaže. Vede k ní jen karta `delete_account`, vždy s podpisem: podepsaná je zpráva souhlasu s kartou
 * a `Actions::run` podpis ověří dřív, než akce smaže klíče zařízení.
 */
final readonly class RequestAccountDeletion implements RequiresSignature, UserAction
{
    /** Účet už ke smazání je. */
    public const string PENDING = 'account_deletion_pending';

    private function __construct(public string $approvedMessage) {}

    public static function fromApproved(ApprovedCommand $command): self
    {
        return new self($command->signedMessage());
    }

    /** @throws Rejection {@see self::PENDING} */
    public function handle(ActionContext $context): array
    {
        $userId = (string) $context->actor->id;
        // Souběžné přihlášení se buď zapíše dřív a tady se odhlásí, nebo počká a nabídne obnovení.
        OwnDevices::lock($userId);
        $now = CarbonImmutable::now()->startOfSecond();
        $eraseAt = AccountDeletion::endOf($now);
        if (DB::table('account_deletions')->insertOrIgnore(['user_id' => $userId, 'requested_at' => $now, 'erase_at' => $eraseAt]) === 0) {
            throw self::pending();
        }
        foreach (OwnDevices::all(null) as $device) {
            (new SignOutDevice($device['id']))->handle($context);
        }
        event(new AccountDeletionChanged($userId));

        return ['erase_at' => $eraseAt->toIso8601ZuluString()];
    }

    public static function pending(): Rejection
    {
        return new Rejection(self::PENDING, 'Účet už je ke smazání.');
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage;
    }
}
