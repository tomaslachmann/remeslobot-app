<?php

namespace App\Domain\Exports\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Messages\PackLink;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Zpřístupní balík pro účetní odkazem bez přihlášení ({@see PackLink}, #1626): zapíše otisk tokenu a prodlouží platnost
 * exportu na dobu platnosti odkazu, takže odkaz i balík končí spolu. Balík, který už e-mailem odešel nebo odchází, nechá
 * být (`shared` = false); zámek exportu drží souběžné souhlasy za sebou. Zpráva, která nedošla, novému odeslání nebrání.
 *
 * Bez oblasti samostatnosti: zakladatel 25. 11. 2026 (#72) „Pokaždé se zeptá (Doporučeno)“, takže vždy karta.
 */
final readonly class SharePack implements Action, ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, WithoutArea
{
    public const string UNAVAILABLE = 'pack_unavailable';

    public function __construct(public string $exportId) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $export = LockedAggregate::find(CompanyExport::class, $this->exportId);
        $sent = RoomMessage::query()->where('link_kind', PackLink::NAME)->where('link_ref', $export->id)
            ->whereNotIn('status', array_map(fn (OutboundStatus $status): string => $status->value, OutboundStatus::dropped()))->exists();
        if ($sent) {
            return ['export_id' => $export->id, 'shared' => false];
        }
        self::assertAvailable($export);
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

    public static function unavailable(): Rejection
    {
        return new Rejection(self::UNAVAILABLE, 'Balík pro účetní už není ke stažení, je potřeba ho připravit znovu.');
    }
}
