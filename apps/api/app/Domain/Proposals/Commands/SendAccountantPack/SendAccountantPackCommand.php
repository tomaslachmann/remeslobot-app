<?php

namespace App\Domain\Proposals\Commands\SendAccountantPack;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Messages\PackClaim;
use App\Domain\Exports\Messages\PackGaps;
use App\Domain\Exports\Messages\PackLink;
use App\Domain\Exports\Messages\PackSentTemplate;
use App\Domain\Exports\Messages\UnsentMonths;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\ReachableChannels;
use App\Domain\Rooms\Outbound\Route\MessageRoute;
use App\Domain\Rooms\Outbound\Route\MessageRoutes;
use App\Domain\Rooms\Outbound\TemplateAreas\AccountantPack\AccountantPackArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateRules;
use App\Domain\Rules\RuleTarget;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Karta „Poslat balík pro účetní?“ (#1626, UC-3 story #72): souhlas pošle člověku s rolí účetní e-mail s odkazem na
 * hotový balík ({@see PackLink}). Vstup je balík, člověk a adresa z karty (`export_id`, `person_id`, `email`). Karta bez hotového balíku, pro
 * člověka bez role účetní nebo bez e-mailu, na který jde psát, ani nad balíkem, který už odešel, nevznikne a důvod dostane
 * Bára, aby se doptala.
 *
 * Bez podpisu: nemění částku ani doklad. Text karty říká adresu, na kterou e-mail půjde; vybírá ji totéž pravidlo jako
 * odeslání ({@see MessageRoutes}). Změní-li se do souhlasu, e-mail neodejde: řemeslník souhlasil s jinou adresou. Zpráva jde stejnou cestou jako ostatní zprávy na pokyn řemeslníka
 * ({@see CustomerOutbox}, původ `tradesman`) a odejde hned.
 *
 * Tentýž balík odejde jednou, i po druhé kartě: hlídá to {@see SharePack} pod zámkem exportu. Znovu jde poslat, jen když
 * předchozí zpráva nedošla. Balík, který mezitím zastaral ({@see SharePack::outdated()}), neodejde ({@see self::replaced()}).
 *
 * Kartu smí místo řemeslníka schválit dohoda o podkladech pro účetní ({@see GrantedByAgreement}); výchozí není, takže se Bára
 * zeptá. Zakáže-li dohoda účetní sama psát, karta počká na řemeslníka, stejně jako faktura (zakladatel 22. 12. 2026:
 * „Počkat na mě (Doporučeno)“).
 */
final readonly class SendAccountantPackCommand implements ComposesText, GrantedByAgreement, LabelsKind, ReportsOutcome
{
    public const string NAME = 'send_accountant_pack';

    /** Kód odmítnutí: člověk nemá roli účetní. */
    public const string NOT_ACCOUNTANT = 'not_accountant';

    /** Kód odmítnutí: účetní nemá e-mail, na který jde psát. */
    public const string NO_EMAIL = 'accountant_without_email';

    /** Kód odmítnutí: účetní si nepřeje, abychom psali. */
    public const string REFUSED = 'accountant_refused';

    /** Kód odmítnutí: účetní má jinou adresu, než kterou říká karta. */
    public const string ADDRESS_CHANGED = 'accountant_address_changed';

    /** Balík chodí jen e-mailem. */
    private const string CHANNEL = 'email';

    private const string CODE = 'invalid_payload';

    private const string TEXT = 'Poslat balík pro účetní za %s na %s (%s)? Odkaz v e-mailu bude platit %d dní.';

    private const string INCOMPLETE = ' Co v něm není úplné: %s.';

    private const string REBUILDING = 'Balík mezitím zastaral, tak ho připravuju znovu. Až bude hotový, dám ti vědět.';

    private const string NEWER_READY = 'Balík mezitím zastaral a nový už je připravený. Když mi řekneš, pošlu ho účetní.';

    public function __construct(
        private Actions $actions,
        private ArchiveStore $store,
        private Channels $channels,
        private ReachableChannels $reachable,
        private MessageRoutes $routes,
        private PersonContact $contact,
        private MessageTemplates $templates,
        private CustomerOutbox $outbox,
        private NeverInitiateRules $bans,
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
            [$export, $person] = $this->checked($input);
            $address = PayloadFields::text($input, 'email', self::CODE);
        } catch (Rejection) {
            return null;
        }

        $pack = PackClaim::of($export);
        $gaps = PackGaps::onCard($export);
        $unsent = UnsentMonths::before($export);

        return sprintf(self::TEXT, $pack->spokenMonth(), $address, $person->display_name ?? 'bez jména', PackLink::VALID_DAYS)
            .($pack->beforeMonthEnd ? ' '.PackClaim::BEFORE_MONTH_END : '')
            .(SharePack::sentBefore($export) ? ' '.PackClaim::SENT_BEFORE : '')
            .($gaps === [] ? '' : sprintf(self::INCOMPLETE, implode('; ', $gaps)))
            .($unsent === null ? '' : ' '.$unsent);
    }

    public function outcomeNote(Result $result): string
    {
        return ($result->data['shared'] ?? null) === true
            ? 'Balík odchází účetní e-mailem.'
            : 'Tenhle balík už účetní odešel dřív, podruhé ho neposílám.';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        [$export] = $this->checked($input);
        SharePack::assertNotSent($export->id);
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function grantedActions(array $input): array
    {
        $share = new SharePack(Arr::string($input, 'export_id'), Arr::string($input, 'person_id'));
        $target = RuleTarget::forCustomer(Person::query()->with('roles')->find($share->customerId()));

        return $this->bans->forbidding($target, AccountantPackArea::NAME) === null ? [$share] : [];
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
        $shared = $this->actions->run($actor, new SharePack(PayloadFields::text($command->input, 'export_id', self::CODE), PayloadFields::text($command->input, 'person_id', self::CODE)), $command->idempotencyKey);
        if (! $shared->ok() && $shared->rejectionCode('') === SharePack::OUTDATED) {
            return $this->replaced($actor, $command);
        }
        if (! $shared->ok() || $shared->data['shared'] !== true) {
            return $shared;
        }
        [$export, $person] = $this->checked($command->input);
        $room = $this->contact->room($actor, $person->id, $command->idempotencyKey) ?? throw self::noEmail();
        $content = $this->templates->renderLinked(PackSentTemplate::NAME, new MessageLinkRef(PackLink::NAME, $export->id), PackClaim::of($export));
        // Souhlasila-li dohoda, drží e-mail zákazy jako zprávu, kterou parťák zahajuje sám, i když přijdou až po zařazení.
        $content = Answer::byAgreement($command->answer) ? $content->initiated() : $content;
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
     * Balík z karty už neplatí a neodejde. Novější, který platí, se řekne; jinak se rovnou sestaví nový a hotový se oznámí
     * sám. Měsíc, ve kterém už není co balit, řekne proč.
     *
     * @throws Rejection
     */
    private function replaced(Actor $actor, ApprovedCommand $command): Result
    {
        $export = CompanyExport::query()->findOrFail(PayloadFields::text($command->input, 'export_id', self::CODE));
        $newest = CompanyExport::newest($export->kind, $export->month);
        if ($newest !== null && $newest->id !== $export->id && ! SharePack::outdated($newest)) {
            SharePack::assertNotSent($newest->id);
            if ($newest->downloadable()) {
                return Result::rejected(new Rejection(SharePack::OUTDATED, self::NEWER_READY));
            }
        }
        $started = $this->actions->run($actor, new StartExport($export->kind, LocalDate::fromString((string) $export->month)), "{$command->idempotencyKey}:pack");

        return $started->ok() ? Result::rejected(new Rejection(SharePack::OUTDATED, self::REBUILDING)) : $started;
    }

    /**
     * Adresa, na kterou teď e-mail účetní `$person` půjde; stejná kontrola pro nástroj, který kartu skládá, kartu i odeslání.
     * Čte ve firmě z kontextu volajícího.
     *
     * @throws Rejection člověk není účetní, nepřeje si zprávy, nebo mu e-mailem psát nejde
     */
    public function addressOf(Person $person): string
    {
        if (! PackLink::accountant($person)) {
            throw new Rejection(self::NOT_ACCOUNTANT, 'Balík jde poslat jen člověku, který je zapsaný jako účetní.');
        }
        if (RoomCustomer::personRefused($person->id)) {
            throw new Rejection(self::REFUSED, 'Účetní si nepřeje dostávat zprávy.');
        }

        return $this->address($person->company_id, $person->id) ?? throw self::noEmail();
    }

    /**
     * Balík a účetní z karty, když balík jde stáhnout a e-mail půjde na adresu, kterou karta říká; stejná kontrola pro vznik
     * karty, její text i odeslání. Čte ve firmě z kontextu volajícího.
     *
     * @param  array<string, mixed>  $input
     * @return array{CompanyExport, Person}
     *
     * @throws Rejection
     */
    private function checked(array $input): array
    {
        PayloadFields::only($input, ['export_id', 'person_id', 'email'], [], self::CODE);
        $export = CompanyExport::query()->find((string) PayloadFields::id($input, 'export_id', self::CODE)) ?? throw new Rejection(self::CODE, 'Balík pro účetní neexistuje.');
        $person = Person::query()->with('roles')->find((string) PayloadFields::id($input, 'person_id', self::CODE)) ?? throw new Rejection(self::CODE, 'Člověk neexistuje.');
        SharePack::assertAvailable($export);
        if ($this->addressOf($person) !== PayloadFields::text($input, 'email', self::CODE)) {
            throw new Rejection(self::ADDRESS_CHANGED, 'E-mail účetní se mezitím změnil, tak podklady neodešly.');
        }

        return [$export, $person];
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
