<?php

namespace App\Domain\Rooms\Senders;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\People\Actions\ResolveSender;
use App\Domain\People\Identifiers\Identifier;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\PersonLookup;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Screening\SenderScreens;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;
use LogicException;
use RuntimeException;

/**
 * Kdo zprávu nebo hovor poslal: identifikátor podle kanálu, filtr odesílatelů, párování
 * s člověkem. Používá ji `Inbox` a hovory (#45, `/calls`).
 *
 * Zjištění jen čte; nového člověka založí až {@see self::personId()} samostatným příkazem
 * `ResolveSender`, ne vnořeně v zápisu zprávy (agregát = jedna transakce, ADR 0038).
 */
final readonly class SenderIdentification
{
    public function __construct(
        private Actions $actions,
        private IdentifierTypes $identifierTypes,
        private SenderScreens $screens,
        private PersonLookup $people,
    ) {}

    /**
     * @param  string|null  $address  číslo nebo adresa od poskytovatele; `null`, když ji neposlal
     * @param  string|null  $recipientUserId  člen, kterému patří číslo, na které odesílatel píše nebo volá
     *                                        ({@see IncomingMessage::$recipientUserId}); podle něj se pozná soukromý kontakt.
     *                                        Bez výchozí hodnoty: `null` (soukromé kontakty se nefiltrují) píše volající vědomě
     */
    public function identify(string $companyId, Channel $channel, ?string $address, ?string $recipientUserId): Sender
    {
        return CompanyContext::run($companyId, function () use ($address, $channel, $recipientUserId): Sender {
            try {
                $identifier = $this->identifier($channel, $address);
            } catch (InvalidIdentifier) {
                // Hodnota je osobní údaj, do logu jde jen kanál a druh.
                Log::warning('Odesílatel příchozí zprávy má neplatný identifikátor; zpráva půjde do místnosti bez člověka.', ['channel' => $channel->name(), 'type' => $channel->senderIdentifierType()]);

                return Sender::hidden();
            }
            if ($identifier === null) {
                return Sender::hidden();
            }

            if (($screen = $this->screens->excluding($identifier, $recipientUserId)) !== null) {
                return Sender::excluded($screen);
            }

            $known = $this->people->find($identifier);

            return $known !== null ? Sender::known($known->id) : Sender::new($identifier);
        });
    }

    /**
     * Řádek `person_identifiers`, ze kterého zpráva přišla (#1037): stejná normalizace jako v {@see self::identify()}, čte se
     * až po {@see self::personId()}, kdy identifikátor nového odesílatele už existuje. `null`, když kanál odesílatele
     * identifikátorem neoznačuje, adresa chybí, je neplatná, nebo identifikátor ve firmě není.
     */
    public function identifierId(string $companyId, Channel $channel, ?string $address): ?string
    {
        return CompanyContext::run($companyId, function () use ($channel, $address): ?string {
            try {
                $identifier = $this->identifier($channel, $address);
            } catch (InvalidIdentifier) {
                return null;
            }
            if ($identifier === null) {
                return null;
            }
            $id = PersonIdentifier::query()->where('type', $identifier->type)->where('value_normalized', $identifier->value)->value('id');

            return is_string($id) ? $id : null;
        });
    }

    /**
     * ID člověka, který psal; `null` u skrytého odesílatele. Nového založí `ResolveSender`.
     *
     * @param  PersonRole|null  $newPersonRole  role nového člověka; kontaktní osoba žádnou
     */
    public function personId(Actor $actor, Sender $sender, ?PersonRole $newPersonRole = PersonRole::Customer): ?string
    {
        if ($sender->kind === SenderKind::Excluded) {
            throw new LogicException("Vyřazený odesílatel ({$sender->excludedBy}) se nepáruje.");
        }

        if ($sender->identifier === null) {
            return $sender->personId;
        }

        $result = $this->actions->run($actor, new ResolveSender($sender->identifier->type, $sender->identifier->value, $newPersonRole));
        $personId = $result->data['person_id'] ?? null;

        // Identifikátor je ověřený předem, takže odmítnutí tu je chyba, ne stav zprávy.
        return $result->ok() && is_string($personId) ? $personId : throw new RuntimeException("ResolveSender skončil {$result->outcome->value}: {$result->reason}");
    }

    /**
     * Identifikátor odesílatele z adresy od poskytovatele podle druhu kanálu, ve firmě z kontextu (region čísla). `null`,
     * když kanál odesílatele identifikátorem neoznačuje nebo adresa chybí.
     *
     * @throws InvalidIdentifier adresa není platný identifikátor druhu kanálu
     */
    private function identifier(Channel $channel, ?string $address): ?Identifier
    {
        $type = $channel->senderIdentifierType();

        return $type === null || $address === null ? null : $this->identifierTypes->identify($type, $address);
    }
}
