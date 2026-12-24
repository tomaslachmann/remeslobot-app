<?php

namespace App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Papers\Actions\ReleasePaper;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Json\JsonObjects;

/**
 * Dokument, který jde zákazníkovi s vlastním textem Báry (#2288): verze a odkaz do portálu, pod kterým si ji otevře.
 * Verze je tvrzení zprávy (`claims`), takže u ní zůstane i po odeslání a portál z ní ví, kterou verzi zákazník dostal.
 */
final readonly class AttachedPaper
{
    /** Druh tvrzení zprávy s dokumentem. */
    public const string CLAIM = 'paper';

    private const string CODE = 'invalid_payload';

    public function __construct(public string $paperId, public string $versionId, public MessageLinkRef $link) {}

    /** @return array{claims: list<array{kind: string, paper_id: string, version_id: string}>, link: array{kind: string, ref: string}} části odpovědi na kartě */
    public function reply(): array
    {
        return [
            'claims' => [['kind' => self::CLAIM, 'paper_id' => $this->paperId, 'version_id' => $this->versionId]],
            'link' => ['kind' => $this->link->kind, 'ref' => $this->link->ref],
        ];
    }

    /**
     * Dokument odpovědi `$reply`; `null`, když jde o samotný text.
     *
     * @param  array<string, mixed>  $reply
     *
     * @throws Rejection
     */
    public static function in(array $reply): ?self
    {
        if (! array_key_exists('claims', $reply) && ! array_key_exists('link', $reply)) {
            return null;
        }
        $claims = JsonObjects::listed($reply['claims'] ?? null);
        if (count($claims) !== 1) {
            throw new Rejection(self::CODE, 'Vlastní text nese nejvýš jeden dokument.');
        }
        PayloadFields::only($claims[0], ['kind', 'paper_id', 'version_id'], [], self::CODE);
        PayloadFields::oneOf($claims[0], 'kind', [self::CLAIM], self::CODE);
        $link = PayloadFields::object($reply, 'link', self::CODE);
        PayloadFields::only($link, ['kind', 'ref'], [], self::CODE);

        return new self(
            (string) PayloadFields::id($claims[0], 'paper_id', self::CODE),
            (string) PayloadFields::id($claims[0], 'version_id', self::CODE),
            new MessageLinkRef(PayloadFields::text($link, 'kind', self::CODE), PayloadFields::text($link, 'ref', self::CODE)),
        );
    }

    /** Proč dokument do místnosti `$roomId` už poslat nejde ({@see ReleasePaper::refusal()}, nebo patří jinému zákazníkovi); jinak `null`. */
    public function refusal(string $roomId): ?string
    {
        $refusal = ReleasePaper::refusal($this->paperId, $this->versionId);

        return match (true) {
            $refusal !== null => $refusal->getMessage(),
            $this->release()->customerId() !== RoomCustomer::of($roomId) => 'Dokument teď patří jinému zákazníkovi, tak nic neodešlo.',
            default => null,
        };
    }

    public function release(): ReleasePaper
    {
        return new ReleasePaper($this->paperId, $this->versionId);
    }
}
