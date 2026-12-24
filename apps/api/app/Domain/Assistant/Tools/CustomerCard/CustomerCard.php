<?php

namespace App\Domain\Assistant\Tools\CustomerCard;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\ChannelWish\ChannelWish;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\Paper\PaperAttachment;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\CustomerReply\ReplyRoute;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\ContactPerson\ContactThread;
use App\Domain\Rooms\Outbound\ReachableChannels;
use App\Domain\Rooms\Outbound\Route\MessageRoute;
use App\Support\Tenancy\CompanyContext;

/**
 * Karta se zprávou zákazníkovi, kterou Bára napsala v rozhovoru s řemeslníkem nebo v zamyšlení (#1281 A4): věta, komu
 * zpráva půjde, a výsledek založení pro model. Jedno místo pro karty se zprávou zákazníkovi, ať zní a chovají se stejně; dnes vlastní text Báry ke schválení (`write_customer`,
 * #2072, od #2064 jediný nástroj zprávy z rozhovoru s řemeslníkem).
 *
 * Vlastní text ke schválení ({@see ownText()}, návrh #2064 díl 1): když modul psaní řekne, že zpráva potřebuje souhlas
 * řemeslníka ({@see CustomerWriting::needsApproval()}), vznikne karta z textu, který už prošel kontrolou tvrzení. Druhé
 * volání modelu ani druhá kontrola není: řemeslník schvaluje přesně to znění. Zpráva je Bářina (obsah {@see OwnTextReply})
 * s původem podle režimu tahu ({@see TurnMode::proposalOrigin()}): z rozhovoru i ze zamyšlení `tradesman`, po souhlasu odejde
 * hned a v noci karta nabídne „Ráno v …“ (zakladatel 23. 12. 2026: „Odejde hned jako z rozhovoru (Doporučeno)“).
 * Model dostane výsledek, ne mechaniku:
 * nic neodešlo, a od jádra tahu, že zpráva čeká na ano řemeslníka. Obnovený tah druhou kartu nezaloží ({@see replayedOwnText()}).
 *
 * Bere se z kontejneru až při volání (`TurnTools` žije celý běh workeru).
 */
final readonly class CustomerCard
{
    /**
     * Fakt bez slovníku mechaniky (rozhodnutí zakladatele 9. 12. 2026). Na co zpráva čeká a id pro nástroje připojí jádro tahu
     * jako u každé čekající karty (`WaitingStepNote`, {@see raised()}), tady se to neopakuje (review #2153 S3). TODO(#746): bez evalu.
     */
    public const string PENDING = 'Zákazníkovi zatím nic neodešlo.';

    /**
     * Komu zpráva opravdu jde, jako fakt za výsledkem odeslání i karty (živá zkouška #2142: S3, zpráva šla zákazníkovi
     * místnosti a Bára tvrdila jiné jméno z věty řemeslníka). `%s` je {@see Person::shownName()}. TODO(#746): text pro model bez evalu.
     */
    public const string RECIPIENT = ' Příjemce: %s. Komu jsi napsala, řekni řemeslníkovi podle toho; když myslel někoho jiného, řekni mu to po pravdě.';

    /** Začátek výsledku, když karta s vlastním textem nevznikla; za ním je důvod. */
    public const string NOT_PENDING = 'Zprávu ke schválení se nepodařilo připravit, nic neodešlo';

    /** Věta karty: komu to půjde a jestli to takhle může odejít; ženský, mužský tvar. */
    private const array CARD = ['Komu: %s. Napsala bych takhle. Můžu to poslat?', 'Komu: %s. Napsal bych takhle. Můžu to poslat?'];

    /** Věta karty s dokumentem (#2288): `%2$s` je jeho název; ženský, mužský tvar. */
    private const array PAPER_CARD = ['Poslat dokument „%2$s“? Komu: %1$s. Napsala bych k němu takhle.', 'Poslat dokument „%2$s“? Komu: %1$s. Napsal bych k němu takhle.'];

    /** Člověk bez jména i identifikátoru; v kartě stojí samostatně. */
    private const string UNNAMED = 'zákazník';

    public function __construct(private AssistantPersonas $personas, private Proposals $proposals, private Actions $actions) {}

    /**
     * Věta karty firmy `$companyId`: příjemce z částí `$recipient` (jméno, kontakt; chybějící vynechá, bez žádné
     * „zákazník“) a za ním `$via`, kudy zpráva půjde, když ji někdo určil.
     *
     * @param  list<string|null>  $recipient
     */
    public function sentence(string $companyId, array $recipient, ?string $via = null, ?PaperAttachment $paper = null): string
    {
        $gender = $this->personas->of($companyId)->gender;
        $parts = array_filter($recipient, fn (?string $part) => $part !== null);

        return sprintf($gender->pick(...($paper === null ? self::CARD : self::PAPER_CARD)), implode(', ', array_filter([$parts === [] ? self::UNNAMED : implode(', ', $parts), $via])), $paper?->title());
    }

    /**
     * Výsledek založení karty `$raised` firmy `$companyId`, který se týká jejího příjemce; co o něm Bára ví, přiloží jádro tahu
     * (#933), stejně jako na co karta čeká a její id (čekající karta, {@see ToolOutcome::waitingCard()}).
     */
    public function raised(string $companyId, Result $raised, string $ready, string $failed): ToolOutcome
    {
        $outcome = ToolOutcome::ofProposal($raised, $ready, $failed)->waitingCard();

        return $outcome->proposalId === null ? $outcome : $outcome->touching(...$this->recipient($companyId, $outcome->proposalId));
    }

    /**
     * Karta s vlastním textem Báry `$text` do místnosti `$room` příjemci `$personId`, který prošel kontrolou tvrzení;
     * `$writing` je modul psaní režimu, který dodá výsledek pro model; `$topic` je téma, které
     * u něj Bára označila (při schválení podle něj rozhodne dohoda „nikdy nezahajuj“, {@see OwnTextReply}).
     * Kanál z volání ({@see ChannelWish::of()}, #1592) jde do příkazu i do věty karty: text psaný s představením pro ten
     * kanál odejde jím, ne výchozím. Věta ukáže jméno i kontakt, kam zpráva odejde, obojí od příjemce trasy ({@see self::contact()}; kontaktní osoba, která
     * psala naposledy, místo zákazníka místnosti, #788), jak platí ve chvíli vzniku karty; dnešní adresu nese `recipient` karty, ať
     * řemeslník rozezná stejná jména a pozná zákazníka bez jména (#1996, #478); stejně jako dřív karta znění z věty řemeslníka.
     *
     * S dokumentem `$paper` (#2288) karta nese i jeho verzi a pod textem odkaz do portálu; s `$byAgreement`
     * ji smí hned vyřídit dohoda o posílání dokumentů ({@see CardByAgreement}), jinak čeká na řemeslníka.
     *
     * TODO(#296): věta je kopie osobních údajů v obsahu návrhu a ve vstupu `RaiseProposal` v `action_invocations`; výmaz člověka je musí smazat.
     */
    public function ownText(ToolCall $call, ToolRun $run, string $room, ?string $personId, string $text, ?string $topic, CustomerWriting $writing, ?PaperAttachment $paper = null, bool $byAgreement = false): ToolOutcome
    {
        $companyId = $run->turn->companyId;
        $wish = app(ChannelWish::class);
        // Kontaktní osoba v místnosti zákazníka (#137): příjemce nese vstup, na který zpráva odpovídá, i po schválení.
        $replyTo = CompanyContext::run($companyId, fn (): ?string => app(ContactThread::class)->inputOf($room, $personId));
        try {
            $attached = $paper === null ? [] : CompanyContext::run($companyId, fn (): array => $paper->attached($run)->reply());
        } catch (Rejection) {
            return ToolOutcome::error(PaperAttachment::NO_LINK);
        }
        $command = CustomerReplyCommand::call(app(TurnModes::class)->of($run->turn->mode)->proposalOrigin(), ['text' => $paper === null ? $text : PaperAttachment::withLink($text), ...($topic === null ? [] : ['topic' => $topic]), ...$attached], $replyTo, OwnTextReply::NAME, ChannelWish::of($call));
        [$recipientId, $recipient] = CompanyContext::run($companyId, function () use ($companyId, $personId, $room, $run, $command): array {
            $route = app(ReplyRoute::class)->chosen($command->input, $companyId, $room, $run->turn->id, partOfConversation: false);
            $recipientId = $route?->recipient()->personId ?? $personId;
            $person = $recipientId === null ? null : Person::query()->find($recipientId);

            return [$recipientId, $person === null ? [] : [$person->display_name, $route === null ? null : $this->contact($route)]];
        });
        $deferral = new Deferral(
            new SubjectRef(RoomSubject::NAME, $room),
            $this->sentence($companyId, $recipient, $wish->words($call), $paper),
            $command,
        );

        $raised = $this->raised($companyId, $this->proposals->raise($run->actor(), $run->approval($call, $deferral)), $writing->pending($run, $recipientId), self::NOT_PENDING);

        return ($byAgreement && $paper !== null && $raised->proposalId !== null ? app(CardByAgreement::class)->decided($run, $raised->proposalId, $raised->actionInvocationId) : null) ?? $raised;
    }

    /**
     * Kontakt, na který by zpráva trasou `$route` odešla, v zápisu pro čtení: trasa schválené karty ({@see ReplyRoute::chosen()})
     * a adresa z odeslání kanálu ({@see ReachableChannels::addressIn()}), stejně jako `recipient` karty v API (#788); žádné
     * druhé hledání kontaktu. `null`, když kanál adresu nemá (výloha). Ve firmě z kontextu volajícího.
     */
    private function contact(MessageRoute $route): ?string
    {
        $channel = app(Channels::class)->get($route->channel);
        $address = app(ReachableChannels::class)->addressIn($channel, $route->recipient())['address'] ?? null;
        $type = $channel->senderIdentifierType();

        return $address === null || $type === null ? $address : app(IdentifierTypes::class)->get($type)->shown($address);
    }

    /** {@see self::RECIPIENT} pro člověka `$personId` firmy `$companyId`; prázdné, když ho nejde pojmenovat. */
    public function recipientFact(string $companyId, ?string $personId): string
    {
        $name = $personId === null ? null : CompanyContext::run($companyId, fn (): ?string => Person::query()->find($personId)?->shownName());

        return $name === null ? '' : self::recipientNamed($name);
    }

    /** {@see self::RECIPIENT} pro příjemce jménem `$name`. */
    public static function recipientNamed(string $name): string
    {
        return sprintf(self::RECIPIENT, $name);
    }

    /** Karta s vlastním textem, kterou toto volání už založilo (obnovený tah), nebo `null`. */
    public function replayedOwnText(ToolRun $run, CustomerWriting $writing): ?ToolOutcome
    {
        $decided = app(CardByAgreement::class)->resumed($run);
        $raised = $decided !== null ? null : $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);

        return $raised === null ? $decided : $this->raised($run->turn->companyId, $raised, $writing->pending($run, null), self::NOT_PENDING);
    }

    /**
     * Komu karta jde, podle karty samotné: obnovený tah příjemce znovu nehledá.
     *
     * @return list<RecordAddress>
     */
    private function recipient(string $companyId, string $proposalId): array
    {
        return CompanyContext::run($companyId, function () use ($proposalId): array {
            $card = Proposal::query()->find($proposalId);
            $customer = $card === null ? null : ($this->proposals->customerRoomsOf([$card])[$card->id]['customer'] ?? null);

            return $customer === null ? [] : PersonTargets::addresses([$customer]);
        });
    }
}
