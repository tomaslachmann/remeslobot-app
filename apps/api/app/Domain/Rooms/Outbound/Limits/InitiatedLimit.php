<?php

namespace App\Domain\Rooms\Outbound\Limits;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\HardLimit;
use App\Domain\Company\Company;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\RoomMessage;
use App\Support\Database\TransactionLock;
use Illuminate\Support\Str;

/**
 * Pevná hranice: parťák témuž zákazníkovi (místnosti) sám zahájí nejvýš 3 zprávy za den
 * (K10). Den je kalendářní den v čase firmy, půlnoc–půlnoc (rozhodnutí zakladatele
 * 3. 11. 2026, bod 4), podle `local_date` při zařazení. Počítá jen původy, které se do stropu
 * počítají ({@see MessageOrigins::limited()}), a všechny jejich zprávy toho dne bez ohledu
 * na stav. Moje rozhodnutí (implementace): počítají se i vrácené a stažené, strop hlídá, jak
 * často parťák zkusí zákazníka oslovit; „zákazník“ je místnost (člověk má jednu).
 *
 * Kontrola běží v transakci příkazu a drží zámek místnosti stropu až do commitu, takže dvě
 * souběžné zprávy se spočítají za sebou a čtvrtá neprojde ani v souběhu.
 */
final readonly class InitiatedLimit implements HardLimit
{
    public const int PER_DAY = 3;

    public function __construct(private MessageOrigins $origins) {}

    public function check(Actor $actor, Action $action): ?string
    {
        if (! $action instanceof QueueMessage || ! $this->origins->of($action->initiatedBy)->countsTowardLimit() || ! Str::isUuid($action->roomId)) {
            return null;
        }
        TransactionLock::acquire('outbound_limit', "{$actor->companyId}:{$action->roomId}");
        $today = (string) Company::current()->timezone->localDate(now());
        $count = RoomMessage::query()
            ->where('room_id', $action->roomId)
            ->where('direction', MessageDirection::Outbound)
            ->whereIn('initiated_by', $this->origins->limited())
            ->where('local_date', $today)
            ->count();

        return $count >= self::PER_DAY
            ? sprintf('Parťák dnes tomuto zákazníkovi sám napsal už %d zprávy, víc než %d za den sám nezahájí.', $count, self::PER_DAY)
            : null;
    }
}
