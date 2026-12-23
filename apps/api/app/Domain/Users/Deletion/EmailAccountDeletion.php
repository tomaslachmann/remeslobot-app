<?php

namespace App\Domain\Users\Deletion;

use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\EmailMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Users\Profile;
use App\Support\Tenancy\UserContext;
use App\Support\Time\SpokenTime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Oznámení s datem smazání účtu (#323) e-mailem na adresu z registrace: po žádosti je uživatel odhlášený ze všech
 * zařízení, takže push ani rozhovor ho nezastihnou. Kdo e-mail nemá (přihlášení přes Apple a Google), datum uvidí na
 * kartě „Obnovit účet“ po přihlášení. Obnovený účet e-mail nedostane, ani když úloha běží až po obnovení.
 *
 * Je to jediné oznámení s datem, proto se úloha opakuje, dokud poskytovatel e-mail nepřijme; i když se výsledek neví:
 * dvakrát totéž oznámení nevadí, žádné ano.
 */
final readonly class EmailAccountDeletion implements ShouldQueue
{
    public const string SUBJECT = 'Účet v Remeslobotovi se smaže';

    /** `%s` je den smazání s měsícem slovem („22. ledna“). */
    public const string TEXT = "Účet v Remeslobotovi se smaže %s i se vším, co v něm je.\n\n"
        ."Do té doby ho můžeš obnovit: přihlas se do aplikace a potvrď obnovení.\n\n"
        .'Jestli o smazání účtu nevíš, přihlas se a obnov ho co nejdřív.';

    public function __construct(private EmailDriver $driver) {}

    public function handle(AccountDeletionChanged $event): void
    {
        [$deletion, $email, $companies] = UserContext::run($event->userId, fn (): array => [
            AccountDeletion::own(), DB::table('user_emails')->where('user_id', $event->userId)->value('email'), Profile::companies(),
        ]);
        if ($deletion === null || ! is_string($email) || $companies === [] || ! $this->driver->delivers()) {
            return;
        }
        $day = SpokenTime::date($companies[0]->timezone->localDate($deletion->eraseAt));
        $result = $this->driver->send(EmailMessage::system($email, self::SUBJECT, sprintf(self::TEXT, $day)));
        if ($result->status !== OutboundStatus::Sent) {
            throw new RuntimeException("E-mail o smazání účtu uživatele {$event->userId} neodešel: ".($result->reason ?? $result->status->value));
        }
    }
}
