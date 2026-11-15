<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Company\Company;
use App\Domain\Memories\MemoryAudience;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Složka subjektu (#225) přes veřejné `Dossier::for()`, ve firmě z kontextu. */
final class Dossiers
{
    /**
     * Složka jako text pro model.
     */
    public static function text(Company $company, string $type, string $id, ?MemoryAudience $audience = null): string
    {
        return CompanyContext::run($company->id, fn () => app(Dossier::class)->for($type, $id, CarbonImmutable::now(), $audience ?? MemoryAudience::firm()));
    }

    /**
     * Data složky bez hlavičky.
     *
     * @return array<string, mixed>
     */
    public static function of(Company $company, string $type, string $id, ?MemoryAudience $audience = null): array
    {
        [, $json] = explode("\n", self::text($company, $type, $id, $audience), 2);

        /** @var array<string, mixed> */
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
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
