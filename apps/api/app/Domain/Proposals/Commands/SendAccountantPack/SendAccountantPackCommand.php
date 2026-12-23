<?php

namespace App\Domain\Proposals\Commands\SendAccountantPack;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Messages\PackClaim;
use App\Domain\Exports\Messages\PackLink;
use App\Domain\Exports\Messages\PackSentTemplate;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\ReachableChannels;
use App\Domain\Rooms\Outbound\Route\MessageRoute;
use App\Domain\Rooms\Outbound\Route\MessageRoutes;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Karta „Poslat balík pro účetní?“ (#1626, UC-3 story #72): souhlas pošle člověku s rolí účetní e-mail s odkazem na
 * hotový balík ({@see PackLink}). Vstup je balík a člověk (`export_id`, `person_id`). Karta bez hotového balíku, pro
 * člověka bez role účetní nebo bez e-mailu, na který jde psát, nevznikne a důvod dostane Bára, aby se doptala.
 *
 * Bez podpisu: nemění částku ani doklad. Text karty říká adresu, na kterou e-mail půjde; vybírá ji totéž pravidlo jako
 * odeslání ({@see MessageRoutes}). Zpráva jde stejnou cestou jako ostatní zprávy na pokyn řemeslníka
 * ({@see CustomerOutbox}, původ `tradesman`) a odejde hned.
 *
 * Tentýž balík odejde jednou, i po druhé kartě: hlídá to {@see SharePack} pod zámkem exportu. Znovu jde poslat, jen když
 * předchozí zpráva nedošla. Kdo kartu nabídne: TODO(#1625).
 */
final readonly class SendAccountantPackCommand implements ComposesText, LabelsKind, ReportsOutcome
{
    public const string NAME = 'send_accountant_pack';

    /** Kód odmítnutí: člověk nemá roli účetní. */
    public const string NOT_ACCOUNTANT = 'not_accountant';

    /** Kód odmítnutí: účetní nemá e-mail, na který jde psát. */
    public const string NO_EMAIL = 'accountant_without_email';

    /** Kód odmítnutí: účetní si nepřeje, abychom psali. */
    public const string REFUSED = 'accountant_refused';

    /** Balík chodí jen e-mailem. */
    private const string CHANNEL = 'email';

    private const string CODE = 'invalid_payload';

    private const string TEXT = 'Poslat balík pro účetní za %s na %s (%s)? Odkaz v e-mailu bude platit %d dní.';

    private const string INCOMPLETE = ' Něco v balíku chybí, seznam je v něm přiložený.';

    public function __construct(
        private Actions $actions,
        private ArchiveStore $store,
        private Channels $channels,
        private ReachableChannels $reachable,
        private MessageRoutes $routes,
        private PersonContact $contact,
        private MessageTemplates $templates,
        private CustomerOutbox $outbox,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'poslání balíku účetní';
    }

    /** „Poslat balík pro účetní za říjen 2026 na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní.“ */
    public function text(array $input): ?string
    {
        try {
            [$export, $person, $address] = $this->checked($input);
        } catch (Rejection) {
            return null;
        }

        return sprintf(self::TEXT, PackClaim::of($export)->spokenMonth(), $address, $person->display_name ?? 'bez jména', PackLink::VALID_DAYS)
            .($export->missing > 0 ? self::INCOMPLETE : '');
    }

    public function outcomeNote(Result $result): string
    {
        return ($result->data['shared'] ?? null) === true
            ? 'Balík odchází účetní e-mailem.'
            : 'Tenhle balík už účetní odešel dřív, podruhé ho neposílám.';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        $this->checked($input);
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    /**
     * Zpřístupnění balíku a zařazení e-mailu v jednom uloženém bodě: když e-mail nejde zařadit, odkaz nevznikne a platnost
     * balíku se nezmění. Soubor se prodlouží až nakonec, ať po odmítnutí nepřežije svou platnost.
     */
    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return CompanyContext::run($command->companyId, function () use ($actor, $command): Result {
            DB::beginTransaction();
            try {
                $result = $this->send($actor, $command);
                DB::commit();

                return $result;
            } catch (Rejection $rejection) {
                DB::rollBack();

                return Result::rejected($rejection);
            } catch (Throwable $failure) {
                DB::rollBack();

                throw $failure;
            }
        });
    }

    /** @throws Rejection e-mail nejde zařadit, nebo archiv mezitím zmizel; uložený bod se vrátí */
    private function send(Actor $actor, ApprovedCommand $command): Result
    {
        $shared = $this->actions->run($actor, new SharePack(PayloadFields::text($command->input, 'export_id', self::CODE)), $command->idempotencyKey);
        if (! $shared->ok() || $shared->data['shared'] !== true) {
            return $shared;
        }
        [$export, $person] = $this->checked($command->input);
        $room = $this->contact->room($actor, $person->id, $command->idempotencyKey) ?? throw self::noEmail();
        $content = $this->templates->renderLinked(PackSentTemplate::NAME, new MessageLinkRef(PackLink::NAME, $export->id), PackClaim::of($export));
        $sent = $this->outbox->send($actor, $room, $content, InitiatedBy::Tradesman, "{$command->idempotencyKey}:message", via: self::CHANNEL, reachableOnly: true);
        if (! $sent->ok()) {
            throw new Rejection($sent->rejectionCode('send_failed'), $sent->reason ?? 'E-mail účetní se nepodařilo odeslat.');
        }
        if (! $this->store->extend($export->company_id, $export->id, $export->expires_at ?? CarbonImmutable::now())) {
            throw SharePack::unavailable();
        }

        return $shared;
    }

    /**
     * Balík, účetní a adresa, na kterou e-mail teď půjde; stejná kontrola pro vznik karty, její text i odeslání. Čte ve
     * firmě z kontextu volajícího.
     *
     * @param  array<string, mixed>  $input
     * @return array{CompanyExport, Person, string}
     *
     * @throws Rejection
     */
    private function checked(array $input): array
    {
        PayloadFields::only($input, ['export_id', 'person_id'], [], self::CODE);
        $export = CompanyExport::query()->find((string) PayloadFields::id($input, 'export_id', self::CODE)) ?? throw new Rejection(self::CODE, 'Balík pro účetní neexistuje.');
        $person = Person::query()->with('roles')->find((string) PayloadFields::id($input, 'person_id', self::CODE)) ?? throw new Rejection(self::CODE, 'Člověk neexistuje.');
        SharePack::assertAvailable($export);
        if (! PackLink::accountant($person)) {
            throw new Rejection(self::NOT_ACCOUNTANT, 'Balík jde poslat jen člověku, který je zapsaný jako účetní.');
        }
        if (RoomCustomer::personRefused($person->id)) {
            throw new Rejection(self::REFUSED, 'Účetní si nepřeje dostávat zprávy.');
        }

        return [$export, $person, $this->address($export->company_id, $person->id) ?? throw self::noEmail()];
    }

    /** Adresa, na kterou odeslání e-mail pošle; `null`, když teď není kam. */
    private function address(string $companyId, string $personId): ?string
    {
        $room = RoomCustomer::roomIdOfPerson($personId);
        $route = $room === null ? null : $this->routes->choose($companyId, $room, false, null, self::CHANNEL, true);
        $recipient = $route instanceof MessageRoute ? $route->recipient() : new Recipient($companyId, $room, $personId);

        return $this->reachable->addressIn($this->channels->get(self::CHANNEL), $recipient)['address'] ?? null;
    }

    private static function noEmail(): Rejection
    {
        return new Rejection(self::NO_EMAIL, 'Účetní nemá zapsaný e-mail, na který jde psát.');
    }
}
