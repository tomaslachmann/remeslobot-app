<?php

namespace App\Domain\HandoverProtocols\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\Events\HandoverProtocolEdited;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\Jobs\JobCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Změní nepodepsaný předávací protokol (#279): popis práce, výhrady (prázdný text je smaže) nebo fotky (poslaný seznam
 * nahradí dosavadní). Neposlaná část zůstane. Podepsaný protokol se nemění ({@see HandoverProtocol::forChange()}).
 * Stejná hodnota není změna: bez změny akce nic nezapíše.
 */
final readonly class EditHandoverProtocol implements ConcernsCustomer, CustomerNever, ExpectsVersion, FreeForUser, PersonalInput
{
    /** Kódy měnitelných částí v události a výsledku. */
    public const array FIELDS = ['work', 'reservations', 'photos'];

    /** @param  list<string>|null  $photoFileIds */
    public function __construct(
        public string $protocolId,
        public int $expectedVersion,
        public ?string $work = null,
        public ?string $reservations = null,
        public ?array $photoFileIds = null,
    ) {}

    public function customerId(): string
    {
        return JobCustomer::of(AggregateLookup::find(HandoverProtocol::class, $this->protocolId)->job_id);
    }

    public static function personalInput(): array
    {
        return ['work', 'reservations'];
    }

    /**
     * @throws Rejection podepsaný protokol, nic k úpravě, obsah mimo meze
     * @throws ConflictException protokol má jinou verzi, než volající viděl
     * @throws ModelNotFoundException cizí nebo neexistující protokol (404)
     */
    public function handle(ActionContext $context): array
    {
        $protocol = HandoverProtocol::forChange($this->protocolId, $this->expectedVersion);
        if ($this->work === null && $this->reservations === null && $this->photoFileIds === null) {
            throw new Rejection('nothing_to_edit', 'Pošli aspoň jednu část protokolu: '.implode(', ', self::FIELDS).'.');
        }
        $photos = $protocol->photoFileIds();
        $content = (new HandoverContent(
            $this->work ?? $protocol->work,
            $this->reservations ?? $protocol->reservations,
            $this->photoFileIds ?? $photos,
        ))->checked($protocol->job_id);
        $changes = array_keys(array_filter([
            'work' => $content->work !== $protocol->work,
            'reservations' => $content->reservations !== $protocol->reservations,
            'photos' => $content->photoFileIds !== $photos,
        ]));
        if ($changes === []) {
            return ['protocol_id' => $protocol->id, 'job_id' => $protocol->job_id, 'version' => $protocol->version, 'unchanged' => true];
        }
        $protocol->fill(['work' => $content->work, 'reservations' => $content->reservations])->save();
        if (in_array('photos', $changes, true)) {
            $content->writePhotos($protocol);
        }
        AggregateVersion::advance($protocol, $this->expectedVersion);

        return [...$protocol->recorded($context, HandoverProtocolEdited::class, [
            'fields' => $changes, 'photo_count' => count($content->photoFileIds),
        ]), 'unchanged' => false];
    }
}
