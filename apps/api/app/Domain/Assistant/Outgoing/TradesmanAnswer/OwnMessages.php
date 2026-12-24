<?php

namespace App\Domain\Assistant\Outgoing\TradesmanAnswer;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\OwnWording;
use App\Domain\Assistant\Tools\WriteCustomer\Waiting\WaitingOwnText;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\People\Person;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Zprávy zákazníkům, které Bára v tomhle tahu sama napsala (`write_customer`), jako fakt pro kontrolu odpovědi
 * řemeslníkovi (review #2311 kolo 4 S1): znění, příjemce a stav z databáze (stav karty, nebo zařazená zpráva), bez výsledku
 * nástroje a bez důvodů kontroly zprávy. Nic nedokládají ({@see OwnWording}): kontrola z nich jen pozná, že částka
 * v odpovědi je citace toho, co ve zprávě stojí. Hledá podle klíčů volání tahu (karta s klíčem volání `write_customer`
 * je karta té zprávy), text nečte.
 */
final readonly class OwnMessages
{
    public const string KEY = 'own_messages';

    /** Stav zprávy, kterou odchozí zprávy přijaly (zařazená, nebo už odeslaná); karta nese svůj stav. */
    public const string SENT = 'sent';

    public function __construct(private TurnJournal $journal) {}

    /**
     * @return list<array{text: string, to?: string, state: string}> `to` je jméno příjemce, chybí, když ho nejde pojmenovat; od nejstarší, karty před přijatými zprávami
     */
    public function of(AssistantTurn $turn): array
    {
        $keys = $this->journal->steps($turn)->callKeys(WriteCustomerTool::NAME);
        if ($keys === []) {
            return [];
        }

        return CompanyContext::run($turn->companyId, function () use ($turn, $keys): array {
            $own = [];
            foreach (Proposal::query()->whereIn('idempotency_key', $keys)->orderBy('created_at')->orderBy('id')->get() as $card) {
                $text = data_get($card->payload, 'command.input.reply.text');
                if (is_string($text)) {
                    $own[] = ['text' => $text, ...self::to($turn->companyId, $card->subject_id, WaitingOwnText::replyTo($card)), 'state' => $card->status->value];
                }
            }
            foreach (RoomMessage::query()->whereIn('idempotency_key', $keys)->where('direction', MessageDirection::Outbound)->orderBy('created_at')->orderBy('id')->get() as $message) {
                $own[] = ['text' => (string) $message->body, ...self::to($turn->companyId, $message->room_id, $message->reply_to_id), 'state' => self::SENT];
            }

            return $own;
        });
    }

    /**
     * Komu zpráva místnosti `$room` odpovídající na vstup `$replyTo` jde (zákazník, nebo jeho kontaktní osoba, #137).
     *
     * @return array{to?: string}
     */
    private static function to(string $companyId, string $room, ?string $replyTo): array
    {
        $personId = Addressee::recipient($companyId, $room, $replyTo)->personId;
        $name = $personId === null ? null : Person::query()->with('identifiers')->find($personId)?->shownName();

        return $name === null ? [] : ['to' => $name];
    }
}
