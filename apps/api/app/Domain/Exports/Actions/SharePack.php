<?php

namespace App\Domain\Exports\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Company\Company;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\ExportKind;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Messages\PackClaim;
use App\Domain\Exports\Messages\PackLink;
use App\Domain\People\Person;
use App\Domain\People\PersonCustomer;
use App\Domain\Rooms\Outbound\TemplateAreas\AccountantPack\InAccountantPackArea;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Zpřístupní balík pro účetní odkazem bez přihlášení ({@see PackLink}, #1626): zapíše otisk tokenu a prodlouží platnost
 * exportu na dobu platnosti odkazu, takže odkaz i balík končí spolu. Balík, který už e-mailem odešel nebo odchází, nechá
 * být (`shared` = false); zámek exportu drží souběžné souhlasy za sebou. Zpráva, která nedošla, novému odeslání nebrání.
 * Balík, místo kterého se má sestavit nový, neodejde ({@see self::outdated()}).
 *
 * Patří do oblasti podkladů pro účetní ({@see InAccountantPackArea}): výchozí dohodu nemá, takže se Bára zeptá (zakladatel
 * 25. 11. 2026, #72: „Pokaždé se zeptá (Doporučeno)“), a řemeslník to může dohodou povolit i zakázat. Dohoda platí pro
 * účetní, které balík jde, proto ji akce deklaruje jako svůj cíl ({@see HasTargets}).
 */
final readonly class SharePack implements Action, ConcernsCustomer, ConfirmUntilGranted, CustomerNever, HasTargets, InAccountantPackArea
{
    public const string UNAVAILABLE = 'pack_unavailable';

    /** Kód odmítnutí: balík už účetní odešel nebo odchází. */
    public const string ALREADY_SENT = 'pack_already_sent';

    /** Kód odmítnutí: balík už neplatí, účetní by dostala staré podklady. */
    public const string OUTDATED = 'pack_outdated';

    /** @param  string  $personId  účetní, které balík jde */
    public function __construct(public string $exportId, public string $personId) {}

    public function customerId(): string
    {
        return PersonCustomer::of($this->personId);
    }

    /** Po zpřístupnění odejde účetní e-mail s odkazem: o akci proto rozhodují i dohody o tom, komu Bára sama píše. */
    public function effect(): Effect
    {
        return Effect::Outward;
    }

    public function targets(): array
    {
        return [new Target(Person::ref($this->customerId()), Relation::Recipient)];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $export = LockedAggregate::find(CompanyExport::class, $this->exportId);
        if (self::sent($export->id)) {
            return ['export_id' => $export->id, 'shared' => false];
        }
        // Prošlý balík s novějším hotovým se odmítne jako zastaralý: připravovat další není potřeba.
        if (! self::superseded($export)) {
            self::assertAvailable($export);
        }
        if (self::outdated($export)) {
            throw new Rejection(self::OUTDATED, 'Balík mezitím zastaral.');
        }
        DB::table('company_exports')->where('id', $export->id)->update([
            'link_token_hash' => PackLink::hashOf($export->id),
            'expires_at' => CarbonImmutable::now()->addDays(PackLink::VALID_DAYS)->startOfSecond(),
            'version' => DB::raw('version + 1'),
            'updated_at' => now(),
        ]);

        return ['export_id' => $export->id, 'shared' => true];
    }

    /** @throws Rejection balík není hotový, nebo už vypršel */
    public static function assertAvailable(CompanyExport $export): void
    {
        if (! PackLink::available($export)) {
            throw self::unavailable();
        }
    }

    /**
     * Balík, který už neplatí a místo něj se sestaví nový; jediná definice pro přípravu, poslání, souhlas s kartou i měsíční
     * příkaz. Volá se ve firmě exportu.
     *
     * - Neposlaný: za týž měsíc je hotový novější, jeho měsíc mezitím skončil, nebo se podklady od přípravy změnily
     *   ({@see ExportKind::changed()}; UC-3 story #72: „balík se složí znovu, stará karta propadne“).
     * - Odeslaný z doby před koncem měsíce: jen když se podklady změnily (zakladatel 25. 12. 2026: „Připravit nový, když něco
     *   přibylo (Doporučeno)“). Změněný balík neodejde, takže změna od přípravy je tu i změna od odeslání.
     * - Odeslaný po konci měsíce platí dál: co přibylo, nese další balík jako doplněk.
     */
    public static function outdated(CompanyExport $export): bool
    {
        $early = PackClaim::of($export)->beforeMonthEnd;
        $sent = self::sent($export->id);
        if ($sent && ! $early) {
            return false;
        }
        $monthEnded = Company::current()->today()->firstOfMonth()->compare(LocalDate::fromString((string) $export->month)) > 0;

        return (! $sent && (self::superseded($export) || ($early && $monthEnded))) || app(ExportKinds::class)->get($export->kind)->changed($export);
    }

    /** Je za týž měsíc hotový novější balík? */
    private static function superseded(CompanyExport $export): bool
    {
        return CompanyExport::query()->where('kind', $export->kind)->where('month', $export->month)->where('state', CompanyExport::READY)
            ->whereRaw('(created_at, id) > (?, ?)', [$export->created_at, $export->id])->exists();
    }

    /** Odešel balík už e-mailem, nebo odchází? Zpráva, která nedošla nebo ji řemeslník vrátil, se nepočítá. */
    private static function sent(string $exportId): bool
    {
        return self::messageWith($exportId) !== null;
    }

    /** Poslední zpráva, kterou balík odešel nebo odchází ({@see self::sent()}); `null`, když ho účetní nedostala. Volá se ve firmě exportu. */
    public static function messageWith(string $exportId): ?RoomMessage
    {
        return self::messages()->where('link_ref', $exportId)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * Zprávy s balíkem, které účetní zůstaly. Balík dnes odchází jen e-mailem; až půjde předat jinak, patří to sem taky.
     * Zprávy vymazané účetní nejsou, balík se pak bere jako neposlaný: nová účetní nic nemá.
     *
     * @return Builder<RoomMessage>
     */
    private static function messages(): Builder
    {
        return RoomMessage::kept()->where('link_kind', PackLink::NAME);
    }

    /** ID všech balíků, které účetní odešly nebo odcházejí ({@see self::sent()}), jako poddotaz. Volá se ve firmě exportu. */
    public static function sentPacks(): QueryBuilder
    {
        return self::messages()->select('link_ref')->toBase();
    }

    /** Dostala účetní za týž měsíc už dřívější balík ({@see self::messageWith()})? Volá se ve firmě exportu. */
    public static function sentBefore(CompanyExport $export): bool
    {
        return self::messages()->whereIn('link_ref', CompanyExport::query()->select('id')->where('kind', $export->kind)
            ->where('month', $export->month)->where('created_at', '<', $export->created_at))->exists();
    }

    /** @throws Rejection balík už odešel: karta, která by po souhlasu nic neposlala, nemá vzniknout */
    public static function assertNotSent(string $exportId): void
    {
        if (self::sent($exportId)) {
            throw new Rejection(self::ALREADY_SENT, 'Tyhle podklady už účetní odešly.');
        }
    }

    public static function unavailable(): Rejection
    {
        return new Rejection(self::UNAVAILABLE, 'Balík pro účetní už není ke stažení, je potřeba ho připravit znovu.');
    }
}
