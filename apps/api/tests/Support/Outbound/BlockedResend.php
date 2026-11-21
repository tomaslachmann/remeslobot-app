<?php

namespace Tests\Support\Outbound;

use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/**
 * Scéna úsudku nad „Poslat znovu?“ (#199): e-mail, o kterém se ani po dohledání neví, jestli došel; zákazník pak
 * napsal a řemeslník schválil „Poslat znovu?“. Kurzory konzumentů od „teď“ (podněty, oznámení) založí běh hned na
 * začátku, ať vidí všechno, co scéna zapíše. Čas firmy je úterý 3. 11. 2026 dopoledne.
 */
final class BlockedResend
{
    /**
     * Zpráva, místnost a karta „Poslat znovu?“ do chvíle, kdy řemeslník kartu schválí; zákazník napsal před souhlasem.
     *
     * @return array{message: string, room: string, proposal: string}
     */
    public static function approved(Company $company, InitiatedBy $origin = InitiatedBy::Assistant): array
    {
        $scene = self::asked($company, $origin);
        Outbound::write($company, ['room' => $scene['room'], 'input' => '', 'person' => (string) Outbound::roomPerson($company, $scene['room'])], 'email');
        TestTransport::$send = 'sent';
        Proposals::answer($company, Proposals::tradesman($company), $scene['proposal'], ['decision' => 'approve']);
        app(EventConsumers::class)->run();

        return $scene;
    }

    /**
     * Zpráva s původem `$origin` v neznámém stavu a čekající karta „Poslat znovu?“ k ní; zákazník zatím nenapsal.
     *
     * @return array{message: string, room: string, proposal: string}
     */
    public static function asked(Company $company, InitiatedBy $origin = InitiatedBy::Assistant): array
    {
        app(EventConsumers::class)->run();
        Outbound::at('2026-11-03 10:00');
        $customer = Outbound::customer($company, 'email');
        $message = Outbound::queued($company, Outbound::send($company, $customer['room'], new ReminderTemplate, $origin));
        TestTransport::$send = 'timeout';
        foreach (range(1, Dispatcher::LOOKUPS + 1) as $minute) {
            Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute));
        }

        return ['message' => $message->id, 'room' => $message->room_id, 'proposal' => Outbound::proposals($company)[0]->id];
    }

    /** ID události zastavení `room.resend_blocked` u zprávy, nebo `null`. */
    public static function blockedEvent(Company $company, string $messageId): ?string
    {
        $id = CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'room.resend_blocked')->where('aggregate_id', $messageId)->orderByDesc('seq')->value('id'));

        return is_string($id) ? $id : null;
    }
}
