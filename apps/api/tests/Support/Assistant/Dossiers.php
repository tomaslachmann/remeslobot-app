<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Modes\ThinkingMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Company\Company;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Složka subjektu (#225) přes veřejné `Dossier::for()` pro tah nad subjektem, ve firmě z kontextu. */
final class Dossiers
{
    /** Složka jako text pro model: pro myslící tah Hlídače nad subjektem, začatý v `$at`. */
    public static function text(Company $company, string $type, string $id, ?CarbonImmutable $at = null): string
    {
        $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Watcher, $type, $id, null, (string) Str::uuid7(), 'test-1', $at ?? CarbonImmutable::now());
        $watcher = app(TurnModes::class)->of(AssistantMode::Watcher);
        assert($watcher instanceof ThinkingMode);

        return CompanyContext::run($company->id, fn () => app(Dossier::class)->for($watcher, $turn));
    }

    /**
     * Data složky bez hlavičky a bez dohod.
     *
     * @return array<string, mixed>
     */
    public static function of(Company $company, string $type, string $id, ?CarbonImmutable $at = null): array
    {
        [, $json] = explode("\n", self::text($company, $type, $id, at: $at), 3);

        /** @var array<string, mixed> */
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /** Blok dohod za datovou částí; prázdný, když žádná neplatí. */
    public static function agreements(Company $company, string $type, string $id): string
    {
        return explode("\n\n", self::text($company, $type, $id), 2)[1] ?? '';
    }

    /** Místnost člověka. */
    public static function room(Company $company, string $personId): string
    {
        return (string) CompanyContext::run($company->id, fn () => RoomCustomer::roomIdOfPerson($personId));
    }

    /**
     * Změní zprávu mimo hranice aplikace (stav, čas, kapitola): složka jen čte, jak se tam zpráva dostala, je jedno.
     *
     * @param  array<string, mixed>  $columns
     */
    public static function patchMessage(string $messageId, array $columns): void
    {
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $messageId)->update($columns);
    }
}
