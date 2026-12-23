<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\PersonLookup;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Quarantine\Extraction;
use App\Domain\Quarantine\Quarantine;
use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\Actions\SettleQuarantine;
use App\Domain\Rooms\Channels\QuarantinedChannel;
use App\Domain\Rooms\InboundQuarantine\ScreenInboundMessage;
use App\Domain\Rooms\InboundRouting\InboundRoute;
use App\Domain\Rooms\Internal\InboundChecks;
use App\Domain\Rooms\Internal\InboundIdentity;
use App\Domain\Rooms\Screening\HoldsMessage;
use App\Domain\Rooms\Screening\SenderScreens;
use App\Domain\Rooms\Senders\Sender;
use App\Domain\Rooms\Senders\SenderIdentification;
use App\Domain\Rooms\Senders\SenderKind;
use App\Domain\SpendingCap\ReducedMode\ReducedModeInEffect;
use App\Support\Database\Jsonb;
use App\Support\Database\NulInJsonb;
use App\Support\Database\OutsideTransaction;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Jediný vstup příchozích zpráv do místností (šev 1). Adaptér kanálu (výloha #23, SMS #37,
 * mail #38, telefon #45, sdílení #85, portál #274) zná firmu, které zpráva přišla, a předá zprávu, jak
 * ji dostal.
 *
 * Nejdřív jen čte a kontroluje: kanál, ID poskytovatele, lidé z adaptéru, odesílatel
 * ({@see SenderIdentification}) a opakované doručení. Odmítnutí, vyřazený odesílatel ani
 * duplicita tak nic nezapíšou (ani osobní údaje do záznamu příkazů). V kontrolách zapisuje jen filtr
 * `private_contact` příkazy s vyprázdněným vstupem: jednorázovou otázku z #236 u soukromého kontaktu, který je zároveň
 * zákazník (zpráva se uloží), a zadržení zprávy z čísla, které je jen v kontaktech telefonu, s kartou „Je to zákazník?“
 * ({@see HoldsMessage}, #238; do místnosti se zpráva dostane až po odpovědi). Pak dva samostatné
 * příkazy (agregát = jedna transakce, ADR 0038): `ResolveSender` u nového odesílatele
 * a {@see ReceiveMessage}, který kontroly pod zámkem zopakuje proti souběhu a zprávu odesílatele poznaného podle čísla
 * nebo adresy nechá nasměrovat moduly {@see InboundRoute} (kontaktní osoba zakázky, #137).
 *
 * Zprávu kanálu s karanténou ({@see QuarantinedChannel}: mail, SMS, sdílení, portál) příjem uloží jako čekající
 * na karanténu ({@see Extraction::PENDING}) a model nevolá: webhook poskytovatele odpoví hned, jinak by model
 * přetáhl jeho timeout a opakované doručení by karanténu platilo znovu (#1121, #1758). Přečte ji až
 * {@see self::screen()} v jobu ({@see ScreenInboundMessage}) a teprve pak na ni začne tah (`room.message_screened`);
 * do té doby ji tah nevezme (`RoomTurnSubject::inputs()`). Výsledek se uloží u zprávy a tah ho dostane
 * vedle textu. Když karanténa selže, tah zprávu dostane s textem a příznakem `failed` (#105).
 *
 * V úsporném režimu a nad tvrdým stropem útraty ({@see ReducedModeInEffect}) karanténa model nevolá (#1136): u spamu
 * nebo smyčky s botem by to byla útrata firmy bez stropu. Rozhoduje stav v okamžiku jobu. Zpráva se uloží jako
 * vynechaná ({@see Extraction::SKIPPED}, čte se jako nepřečtená) a tah zákazníka, který ji zpracuje, model nevolá taky
 * (`ReducedModeSkip`, #1121): zákazník dostane potvrzení příjmu a zprávu dostane řemeslník předáním. Pravidlo
 * (orchestrátor 17. 11. 2026): karanténa se vynechá právě tam, kde zprávu zpracuje tah, který sám model nevolá. Zprávu ze
 * všech kanálů s karanténou, i sdílenou řemeslníkem, zpracuje tah `customer` (jeho zdroje), na který pojistka platí;
 * hlídá to `InboxReducedModeTest`.
 *
 * Vynechanou zprávu přečte karanténa dodatečně před prvním tahem nad místností, který volá model mimo úsporný režim
 * (tah zákazníka po návratu, navazující tah po odpovědi řemeslníka; `RoomTurnSubject::beforeModel()`, #1758 část B,
 * rozhodnutí orchestrátora 4. 12. 2026), a to nejvýš jednou: výsledek se zapíše jen u zprávy, která je pořád vynechaná.
 * Zprávu, u které karanténa selhala (`failed`), dodatečně nečte. Kdo ji čte dřív (navazující tah v úsporném režimu, který
 * pojistka pouští s modelem, tah řemeslníka, ranní porada nad tvrdým stropem), dostane ji s textem a příznakem `failed`,
 * bez údajů a bez posouzení injekce, tedy se stejnou ochranou jako při výpadku karantény (zakladatel 15. 11. 2026, #105:
 * „S textem a varováním“; orchestrátor 17. 11. 2026, review #1144 S1). Tah řemeslníka a porada ji dodatečně nečtou.
 * `InboxReducedModeLaterTurnsTest` hlídá navazující tah v úsporném režimu a dodatečné čtení po návratu.
 */
final readonly class Inbox
{
    public function __construct(
        private Actions $actions,
        private SenderIdentification $senders,
        private SenderScreens $screens,
        private PersonLookup $people,
        private Quarantine $quarantine,
        private ReducedModeInEffect $reducedMode,
    ) {}

    /**
     * Zpráva, která čekala na výmaz svého odesílatele (#1569), se odmítne až při zápisu. Odesílatele poznaného podle adresy
     * příjem pozná jednou znovu: adresa už nikomu nepatří, takže zprávu dostane nový člověk a neztratí se.
     *
     * @param  Actor|null  $actor  kdo zprávu do místnosti vkládá; výchozí systém firmy (webhook poskytovatele)
     */
    public function receive(string $companyId, IncomingMessage $message, ?Actor $actor = null): ReceivedMessage
    {
        OutsideTransaction::assert('Inbox::receive');
        $received = $this->store($companyId, $message, $actor);

        return $received->rejected === UnmergedPerson::ERASED && $message->senderPersonId === null
            ? $this->store($companyId, $message, $actor)
            : $received;
    }

    private function store(string $companyId, IncomingMessage $message, ?Actor $actor): ReceivedMessage
    {
        $company = Actor::system($companyId);
        $actor ??= $company;

        if ($actor->companyId !== $company->companyId) {
            throw new LogicException('Aktér příjmu zprávy musí být z firmy, které zpráva přišla.');
        }

        try {
            $checked = CompanyContext::run($companyId, fn () => $this->check($companyId, $message));
            if ($checked instanceof ReceivedMessage) {
                return $checked;
            }
            $channel = InboundChecks::channel($message->channel);
        } catch (MessageRejected $rejection) {
            return ReceivedMessage::rejected($rejection);
        }

        $author = $this->senders->personId($actor, $checked, $message->roomPersonId === null ? PersonRole::Customer : null);
        $identifierId = $message->senderPersonId === null ? $this->senders->identifierId($companyId, $channel, $message->senderAddress) : null;

        return ReceivedMessage::fromResult($this->actions->run($actor, new ReceiveMessage(
            channel: $message->channel,
            provider: $message->provider,
            providerMessageId: $message->providerMessageId,
            body: $message->body,
            authorPersonId: $author,
            senderIdentifierId: $identifierId,
            roomPersonId: $message->roomPersonId,
            conversationKey: $message->conversationKey,
            authorKind: $message->authorKind,
            quarantine: $channel instanceof QuarantinedChannel ? Extraction::PENDING : null,
            routed: self::routed($message),
        )));
    }

    /** Určí místnost směrování ({@see InboundRoute})? Jen když adaptér neurčil člověka ani místnost sám. */
    private static function routed(IncomingMessage $message): bool
    {
        return $message->senderPersonId === null && $message->roomPersonId === null;
    }

    /**
     * Přečte karanténou zprávu `$messageId`, která na ni čeká ({@see Extraction::PENDING}) nebo kterou karanténa vynechala
     * v úsporném režimu ({@see Extraction::SKIPPED}), a výsledek uloží u zprávy ({@see SettleQuarantine}). U čekající zprávy
     * pak tah spustí událost `room.message_screened`. Volá ji job ({@see ScreenInboundMessage}), tah nad místností před
     * prvním voláním modelu (dodatečné čtení vynechané zprávy, #1758 část B), seed eval sady s pevnou karanténou (`$by`)
     * a harness testů. Jiná zpráva (přečtená, selhaná, opakované volání) model nevolá. V úsporném režimu a nad tvrdým
     * stropem útraty se model nevolá: čekající zpráva se uloží jako vynechaná, vynechaná zůstane. Volání modelu je mimo
     * transakci za firmu.
     */
    public function screen(string $companyId, string $messageId, ?Quarantine $by = null): void
    {
        $message = CompanyContext::run($companyId, fn (): ?RoomMessage => RoomMessage::query()->find($messageId));
        $stored = $message?->quarantine;
        if ($message === null || ! (Extraction::awaits($stored) || Extraction::skipped($stored))) {
            return;
        }
        /** @var array<string, mixed> $stored pending nebo skipped */
        $reduced = $this->reducedMode->for($companyId);
        if ($reduced && Extraction::skipped($stored)) {
            return;
        }
        $source = $message->channel;
        $result = $reduced
            ? Extraction::SKIPPED
            : CompanyContext::actingFor($companyId, fn (): Extraction => ($by ?? $this->quarantine)->extract($message->body, $source))->toArray();

        $this->settle($companyId, $messageId, $result, $stored);
    }

    /**
     * Karanténa zprávu nepřečte (job vyčerpal pokusy, dočištění po lhůtě): čekající zpráva se uloží jako nepřečtená, ať
     * tah nečeká navždy, a tah ji dostane s textem a příznakem `failed` jako při výpadku karantény (#105). Jinou zprávu
     * (i vynechanou v úsporném režimu) nemění.
     */
    public function giveUpScreening(string $companyId, string $messageId): void
    {
        $this->settle($companyId, $messageId, Extraction::failed()->toArray(), Extraction::PENDING);
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $expected
     */
    private function settle(string $companyId, string $messageId, array $result, array $expected): void
    {
        $this->actions->run(Actor::system($companyId), new SettleQuarantine($messageId, $result, $expected));
    }

    /**
     * Kontroly bez zápisu: odesílatel ke spárování, nebo hotový výsledek (vyřazený, duplicita).
     *
     * @throws MessageRejected
     */
    private function check(string $companyId, IncomingMessage $message): Sender|ReceivedMessage
    {
        $channel = InboundChecks::channel($message->channel);
        InboundChecks::providerMessageId($message->provider, $message->providerMessageId);
        InboundChecks::authorKind($message->authorKind);

        try {
            Jsonb::encode([
                $message->provider,
                $message->providerMessageId,
                $message->body,
                $message->conversationKey,
            ]);
        } catch (NulInJsonb) {
            throw MessageRejected::nulInInput();
        }

        foreach (['sender_person_id' => $message->senderPersonId, 'room_person_id' => $message->roomPersonId] as $field => $personId) {
            if ($personId !== null && ! $this->people->exists($personId)) {
                throw MessageRejected::unknownPerson($field);
            }
        }

        $sender = $message->senderPersonId !== null
            ? Sender::known($message->senderPersonId)
            : $this->senders->identify($companyId, $channel, $message->senderAddress, $message->recipientUserId);

        if ($sender->kind === SenderKind::Excluded) {
            $screen = (string) $sender->excludedBy;
            $this->screens->hold($screen, $message);

            return ReceivedMessage::excluded($screen);
        }

        $stored = InboundChecks::stored($message->provider, $message->providerMessageId, new InboundIdentity(
            $channel->name(),
            $message->authorKind,
            $sender->personId,
            $message->roomPersonId ?? $sender->personId,
            $message->conversationKey,
            $message->body,
            self::routed($message),
        ));

        return $stored !== null ? ReceivedMessage::stored($stored, duplicate: true) : $sender;
    }
}
