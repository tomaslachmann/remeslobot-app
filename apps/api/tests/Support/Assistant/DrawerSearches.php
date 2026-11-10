<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Drawer\Searches\DrawerSearch;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\Appointments;
use Tests\Support\CompanyActions;

/**
 * Hledání ze Šuplíku v testech tahu (#896): otázka řemeslníka scény, běh tahu nad ní a pohled na
 * hledání. Hledání si testy tahu zakládají samy: `StartDrawerSearch` (#848) by s ním poslal i job
 * tahu a fronta v testech běží hned.
 */
final class DrawerSearches
{
    /** Věta, kterou řemeslník dostane, když to Bára nedohledala (žena, tyká). */
    public const string FALLBACK = 'Teď jsem to nedohledala, zkus to říct jinak.';

    /** Otázka řemeslníka scény z lišty v Šuplíku, zapsaná rovnou jeho jménem. */
    public static function ask(Appointments $scene, string $question, ?string $section = 'people'): string
    {
        $insert = new class(['user_id' => $scene->workerId, 'question' => $question, 'section' => $section]) implements Action, Free
        {
            /** @param  array<string, mixed>  $row */
            public function __construct(public array $row) {}

            public function handle(ActionContext $context): array
            {
                return ['id' => DrawerSearch::query()->create($this->row)->id];
            }
        };

        $created = UserContext::run($scene->workerId, fn () => app(Actions::class)->run(Actor::system($scene->company->id), $insert));

        return CompanyActions::string($created->data['id'] ?? null, 'Hledání nevzniklo.');
    }

    /** Jeden běh tahu nad hledáním řemeslníka scény, jak ho pouští job. */
    public static function runTurn(Appointments $scene): bool
    {
        return app(AssistantTurns::class)->run($scene->company->id, DrawerSearchTurnSubject::NAME, $scene->workerId, AssistantMode::DrawerSearch);
    }

    /** Hledání tak, jak ho vidí `$userId` ve firmě `$companyId`. */
    public static function seenBy(string $companyId, string $userId, string $searchId): ?DrawerSearch
    {
        return UserContext::run($userId, fn () => CompanyContext::run($companyId, fn () => DrawerSearch::query()->find($searchId)));
    }

    public static function of(Appointments $scene, string $searchId): DrawerSearch
    {
        return self::seenBy($scene->company->id, $scene->workerId, $searchId) ?? throw new LogicException('Hledání není.');
    }

    /** Hledání tak, jak ho řemeslník scény dostane při čtení: dorovnané, když jeho tah skončil bez zápisu. */
    public static function read(Appointments $scene, string $searchId): DrawerSearch
    {
        return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => DrawerSearch::query()->findOrFail($searchId)->caughtUp()));
    }

    /** Hledání je zrušené, ale jeho tah o tom neví (souběh z #924, zápis mimo akci): zastaví ho jen `overtaken()`. */
    public static function cancel(string $searchId): void
    {
        DB::connection(Connections::OWNER)->table('drawer_searches')->where('id', $searchId)->update(['state' => 'cancelled', 'cancelled_at' => now()]);
    }

    /** Řádek hledání zmizel (zápis mimo akci: mazání hledání zatím nic nedělá). */
    public static function delete(string $searchId): void
    {
        DB::connection(Connections::OWNER)->table('drawer_searches')->where('id', $searchId)->delete();
    }
}
