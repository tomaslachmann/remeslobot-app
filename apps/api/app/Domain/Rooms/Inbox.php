<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\People\PersonLookup;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Quarantine\Extraction;
use App\Domain\Quarantine\Quarantine;
use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\Channels\QuarantinedChannel;
use App\Domain\Rooms\Internal\InboundChecks;
use App\Domain\Rooms\Internal\InboundIdentity;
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
 * duplicita tak nic nezapíšou (ani osobní údaje do záznamu příkazů). Jediný zápis v kontrolách je
 * jednorázová otázka z #236: u soukromého kontaktu, který je zároveň zákazník, ji nabídne filtr
 * `private_contact` (příkaz s vyprázdněným vstupem) a zpráva se uloží. Pak dva samostatné
 * příkazy (agregát = jedna transakce, ADR 0038): `ResolveSender` u nového odesílatele
 * a {@see ReceiveMessage}, který kontroly pod zámkem zopakuje proti souběhu.
 *
 * Zprávu kanálu s karanténou ({@see QuarantinedChannel}: mail, SMS, sdílení, portál) mezi kontrolou
 * a zápisem přečte karanténa ({@see Quarantine}) a výsledek se uloží u zprávy; tah ho dostane
 * vedle textu. Když karanténa selže, zpráva se uloží taky a tah ji dostane s příznakem.
 *
 * V úsporném režimu a nad tvrdým stropem útraty ({@see ReducedModeInEffect}) karanténa model nevolá (#1136): u spamu
 * nebo smyčky s botem by to byla útrata firmy bez stropu. Zpráva se uloží jako nepřečtená ({@see Extraction::failed()})
 * a tah zákazníka, který ji zpracuje, model nevolá taky (`ReducedModeSkip`, #1121): zákazník dostane potvrzení příjmu
 * a zprávu dostane řemeslník předáním. Pravidlo (orchestrátor 17. 11. 2026): karanténa se vynechá právě tam, kde zprávu
 * zpracuje tah, který sám model nevolá. Zprávu ze všech kanálů s karanténou, i sdílenou řemeslníkem, zpracuje tah
 * `customer` (jeho zdroje), na který pojistka platí; hlídá to `InboxReducedModeTest`.
 *
 * Model tu zprávu později přesto čte, a to bez karantény: navazující tah po odpovědi řemeslníka (pojistka ho pouští
 * s modelem i v úsporném režimu), tah zákazníka po návratu z úsporného režimu (vstup tahu nebo historie), tah řemeslníka
 * (kdo a co chtěl) a ranní porada nad tvrdým stropem. Všichni ji dostanou s textem a příznakem `failed`, bez údajů
 * a bez posouzení injekce, tedy se stejnou ochranou jako při výpadku karantény (zakladatel 15. 11. 2026, #105:
 * „S textem a varováním“; orchestrátor 17. 11. 2026, review #1144 S1). `InboxReducedModeLaterTurnsTest` hlídá
 * navazující tah (historie místnosti) a tah po návratu (vstup tahu); tah řemeslníka a porada testem hlídané nejsou.
 * TODO(#1758): zprávu uloženou v úsporném režimu má karanténa přečíst před prvním tahem, který model volá.
 */
final readonly class Inbox
{
    public function __construct(
        private Actions $actions,
        private SenderIdentification $senders,
        private PersonLookup $people,
        private Quarantine $quarantine,
        private ReducedModeInEffect $reducedMode,
    ) {}

    /**
     * Týž příjem s jinou karanténou: pro seed eval sady (karanténa bez modelu, výsledek je pevný,
     * ne změřený). Adaptér kanálu karanténu nevybírá.
     */
    public function screenedBy(Quarantine $quarantine): self
    {
        return new self($this->actions, $this->senders, $this->people, $quarantine, $this->reducedMode);
    }

    /**
     * @param  Actor|null  $actor  kdo zprávu do místnosti vkládá; výchozí systém firmy (webhook poskytovatele)
     */
    public function receive(string $companyId, IncomingMessage $message, ?Actor $actor = null): ReceivedMessage
    {
        OutsideTransaction::assert('Inbox::receive');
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
            // Až po kontrolách: odmítnutá, vyřazená ani opakovaná zpráva model nevolá.
            $extraction = $this->extraction($companyId, $message);
        } catch (MessageRejected $rejection) {
            return ReceivedMessage::rejected($rejection);
        }

        $author = $this->senders->personId($actor, $checked, $message->roomPersonId === null ? PersonRole::Customer : null);

        return ReceivedMessage::fromResult($this->actions->run($actor, new ReceiveMessage(
            channel: $message->channel,
            provider: $message->provider,
            providerMessageId: $message->providerMessageId,
            body: $message->body,
            authorPersonId: $author,
            roomPersonId: $message->roomPersonId,
            conversationKey: $message->conversationKey,
            authorKind: $message->authorKind,
            quarantine: $extraction?->toArray(),
        )));
    }

    /**
     * Co z přijímané zprávy vzala karanténa; `null`, když kanál karanténu nemá, nepřečtená v úsporném režimu.
     * Volání modelu je mimo transakci za firmu.
     *
     * TODO(#1758): karanténa je v požadavku příjmu. Webhook SMS a mailu má příjem potvrdit hned a karanténa
     * má běžet až v jobu před tahem (zpráva uložená jako čekající na karanténu), jinak model může přetáhnout
     * timeout poskytovatele. Karanténa navíc stojí před stropem tahů na zákazníka.
     *
     * @throws MessageRejected neznámý kanál (kontrola ho odmítla už dřív)
     */
    private function extraction(string $companyId, IncomingMessage $message): ?Extraction
    {
        $channel = InboundChecks::channel($message->channel);
        if (! $channel instanceof QuarantinedChannel) {
            return null;
        }

        return $this->reducedMode->for($companyId)
            ? Extraction::failed()
            : CompanyContext::actingFor($companyId, fn (): Extraction => $this->quarantine->extract($message->body, $channel->name()));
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
            return ReceivedMessage::excluded((string) $sender->excludedBy);
        }

        $stored = InboundChecks::stored($message->provider, $message->providerMessageId, new InboundIdentity(
            $channel->name(),
            $message->authorKind,
            $sender->personId,
            $message->roomPersonId ?? $sender->personId,
            $message->conversationKey,
            $message->body,
        ));

        return $stored !== null ? ReceivedMessage::stored($stored, duplicate: true) : $sender;
    }
}
