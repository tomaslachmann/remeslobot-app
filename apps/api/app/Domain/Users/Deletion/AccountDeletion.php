<?php

namespace App\Domain\Users\Deletion;

use App\Domain\Users\Actions\RequestAccountDeletion;
use App\Domain\Users\Actions\RestoreAccount;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Účet ke smazání (CONTEXT: Ochranná lhůta, #323): uživatel o smazání požádal a účet jde do `eraseAt` obnovit.
 * Zapisují ho jen {@see RequestAccountDeletion} a {@see RestoreAccount}; čte se pod RLS uživatele.
 *
 * TODO(#1627): po `eraseAt` účet i firmu bez dalšího člověka vymazat (u přihlášení přes Apple i zrušit token u Applu)
 * a přihlášení po lhůtě odmítnout. Do té doby po lhůtě jen nejde obnovit.
 */
final readonly class AccountDeletion
{
    /** Zakladatel 25. 11. 2026 v #72: „30 dní, pak vše (Doporučeno)“. */
    public const int GRACE_DAYS = 30;

    private function __construct(public CarbonImmutable $eraseAt) {}

    /** Žádost uživatele `$userId`, nebo `null`, když o smazání nepožádal nebo účet obnovil. */
    public static function of(string $userId): ?self
    {
        return UserContext::run($userId, fn (): ?self => self::own());
    }

    /** Žádost uživatele z kontextu ({@see self::of()}). */
    public static function own(): ?self
    {
        $eraseAt = DB::table('account_deletions')->where('user_id', UserContext::active())->value('erase_at');

        return is_string($eraseAt) ? new self(CarbonImmutable::parse($eraseAt)) : null;
    }

    /** Konec lhůty žádosti podané v okamžiku `$requestedAt`. */
    public static function endOf(CarbonImmutable $requestedAt): CarbonImmutable
    {
        return $requestedAt->addDays(self::GRACE_DAYS);
    }

    /** Jde účet ještě obnovit? */
    public function restorable(): bool
    {
        return $this->eraseAt->isFuture();
    }

    /** Konec lhůty na sekundy v UTC, jak ho nese karta i API. */
    public function stamp(): string
    {
        return $this->eraseAt->toIso8601ZuluString();
    }
}
