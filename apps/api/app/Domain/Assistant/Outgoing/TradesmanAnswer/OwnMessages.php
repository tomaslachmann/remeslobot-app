<?php

namespace App\Domain\Assistant\Outgoing\TradesmanAnswer;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\OwnWording;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Zprávy zákazníkům, které Bára v tomhle tahu sama napsala (`write_customer`), jako fakt pro kontrolu odpovědi
 * řemeslníkovi (review #2311 kolo 4 S1): znění a stav z databáze (čeká na jeho ano, vzatá zpátky, odešla), bez výsledku
 * nástroje a bez důvodů kontroly zprávy. Nic nedokládají ({@see OwnWording}): kontrola z nich jen pozná, že částka
 * v odpovědi je citace toho, co ve zprávě stojí. Hledá podle klíčů volání tahu, text nečte.
 */
final readonly class OwnMessages
{
    public const string KEY = 'own_messages';

    /** Stav zprávy, kterou odchozí zprávy přijaly; karta nese svůj stav. */
    public const string SENT = 'sent';

    public function __construct(private TurnJournal $journal) {}

    /**
     * @return list<array{text: string, state: string}> od nejstarší, karty před přijatými zprávami
     */
    public function of(AssistantTurn $turn): array
    {
        $keys = $this->journal->steps($turn)->callKeys(WriteCustomerTool::NAME);
        if ($keys === []) {
            return [];
        }

        return CompanyContext::run($turn->companyId, function () use ($keys): array {
            $own = [];
            foreach (Proposal::query()->where('subject_type', RoomSubject::NAME)->whereIn('idempotency_key', $keys)->orderBy('created_at')->orderBy('id')->get() as $card) {
                $text = data_get($card->payload, 'command.input.reply.text');
                if (is_string($text)) {
                    $own[] = ['text' => $text, 'state' => $card->status->value];
                }
            }
            foreach (RoomMessage::query()->whereIn('idempotency_key', $keys)->where('direction', MessageDirection::Outbound)->orderBy('created_at')->orderBy('id')->get() as $message) {
                $own[] = ['text' => (string) $message->body, 'state' => self::SENT];
            }

            return $own;
        });
    }
}
