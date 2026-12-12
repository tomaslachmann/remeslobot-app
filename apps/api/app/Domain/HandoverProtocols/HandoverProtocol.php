<?php

namespace App\Domain\HandoverProtocols;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Events\EventType;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Předávací protokol u zakázky (CONTEXT: Předávací protokol, #279). Zapisují ho jen akce v `HandoverProtocols\Actions`
 * přes `Actions::run`. Nepodepsaný jde upravit i zahodit; podepsaný (`signed_at`) je neměnný, hlídá to i databáze.
 *
 * @property string $id
 * @property string $company_id
 * @property string $job_id
 * @property int $version posouvá každá akce, která protokol mění (ADR 0038)
 * @property string $work popis předané práce
 * @property string|null $reservations výhrady k předání
 * @property string|null $signature_file_id soubor s podpisem zákazníka
 * @property CarbonImmutable|null $signed_at
 */
final class HandoverProtocol extends Model
{
    use BelongsToCompany, HasUuids;

    /** Podepsaný protokol se nemění. */
    public const string SIGNED = 'handover_protocol_signed';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['version' => 'integer', 'signed_at' => 'immutable_datetime'];
    }

    /**
     * Nepodepsaný protokol pod zámkem s verzí, kterou volající viděl; konflikt verze má přednost před pravidly.
     *
     * @throws Rejection
     */
    public static function forChange(string $id, int $expectedVersion): self
    {
        $protocol = LockedAggregate::find(self::class, $id);
        AggregateVersion::expect($protocol, $expectedVersion);
        if ($protocol->signed_at !== null) {
            throw new Rejection(self::SIGNED, 'Podepsaný protokol se už nemění.');
        }

        return $protocol;
    }

    /**
     * Fotky protokolu v pořadí, jak jsou v protokolu.
     *
     * @return list<string>
     */
    public function photoFileIds(): array
    {
        $ids = DB::table('handover_protocol_photos')->where('protocol_id', $this->id)->orderBy('position')->pluck('file_id')->all();

        return array_values(array_filter($ids, is_string(...)));
    }

    /**
     * Událost s vazbou na zakázku a výsledek akce.
     *
     * @param  class-string<EventType>  $event
     * @param  array<string, mixed>  $payload
     * @return array{protocol_id: string, job_id: string, version: int}
     */
    public function recorded(ActionContext $context, string $event, array $payload = []): array
    {
        $context->record($event, $this->id, ['job_id' => $this->job_id, ...$payload]);

        return ['protocol_id' => $this->id, 'job_id' => $this->job_id, 'version' => $this->version];
    }
}
