<?php

namespace App\Domain\Papers\Sending;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Papers\Actions\ReleasePaper;
use App\Domain\Papers\Papers;
use App\Domain\Papers\PaperVersion;
use App\Domain\Proposals\Proposals;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Json\JsonObjects;

/**
 * Dokument, který jde zákazníkovi se zprávou Báry (#2288). Verze je tvrzení zprávy (`claims`), takže u ní zůstane i po
 * odeslání a portál z ní ví, kterou verzi zákazník dostal.
 */
final readonly class AttachedPaper
{
    /** Druh tvrzení zprávy s dokumentem. */
    public const string CLAIM = 'paper';

    /**
     * Kanál, který dokument donese rovnou v příloze ({@see PaperEmailAttachment}): zpráva s dokumentem jde přednostně jím,
     * ať zákazník nemusí do portálu (zakladatel 25. 12. 2026: „proc bychom pridavali step navic pro zakaznika normalne,
     * kdyz to muze mit v mailu“).
     */
    public const string CHANNEL = 'email';

    private const string CODE = 'invalid_payload';

    public function __construct(public string $paperId, public string $versionId) {}

    /** @return array{claims: list<array{kind: string, paper_id: string, version_id: string}>} část odpovědi na kartě */
    public function reply(): array
    {
        return ['claims' => [['kind' => self::CLAIM, 'paper_id' => $this->paperId, 'version_id' => $this->versionId]]];
    }

    /**
     * Ověří tvrzení odpovědi `$reply` při vzniku karty: nejvýš jeden dokument; jiná tvrzení textu ho neposuzují.
     *
     * @param  array<string, mixed>  $reply
     *
     * @throws Rejection
     */
    public static function validate(array $reply): void
    {
        $claims = array_values(array_filter(JsonObjects::listed($reply['claims'] ?? null), fn (array $claim): bool => ($claim['kind'] ?? null) === self::CLAIM));
        if ($claims === []) {
            return;
        }
        if (count($claims) !== 1) {
            throw new Rejection(self::CODE, 'Vlastní text nese nejvýš jeden dokument.');
        }
        PayloadFields::only($claims[0], ['kind', 'paper_id', 'version_id'], [], self::CODE);
        PayloadFields::id($claims[0], 'paper_id', self::CODE);
        PayloadFields::id($claims[0], 'version_id', self::CODE);
    }

    /**
     * Dokument ověřené odpovědi `$reply`; `null`, když jde o samotný text.
     *
     * @param  array<string, mixed>  $reply
     */
    public static function in(array $reply): ?self
    {
        $claim = array_find(JsonObjects::listed($reply['claims'] ?? null), fn (array $claim): bool => ($claim['kind'] ?? null) === self::CLAIM);
        [$paper, $version] = [$claim['paper_id'] ?? null, $claim['version_id'] ?? null];

        return is_string($paper) && is_string($version) ? new self($paper, $version) : null;
    }

    /** Proč dokument do místnosti `$roomId` už poslat nejde ({@see ReleasePaper::refusal()}, patří jinému zákazníkovi, nebo je pro jiného psaný); jinak `null`. */
    public function refusal(string $roomId): ?string
    {
        $refusal = ReleasePaper::refusal($this->paperId, $this->versionId);
        $recipient = RoomCustomer::of($roomId);

        return match (true) {
            $refusal !== null => $refusal->getMessage(),
            $this->release()->customerId() !== $recipient => 'Dokument teď patří jinému zákazníkovi, tak nic neodešlo.',
            PaperVersion::query()->findOrFail($this->versionId)->customerId() !== $recipient => 'Dokument je psaný pro jiného zákazníka, tak nic neodešlo.',
            default => null,
        };
    }

    /** Má zákazník zprávu s touhle verzí, nebo mu teprve odejde? Čte ve firmě volajícího. */
    public function inMessage(): bool
    {
        return RoomMessage::kept()->whereJsonContains('claims', $this->reply()['claims'])->exists();
    }

    /**
     * Čeká na řemeslníka karta, která zákazníkovi pošle tuhle verzi? Zpráva s dokumentem bez hotového PDF nevznikne
     * ({@see ReleasePaper::refusal()}), takže na PDF může čekat jen karta. Čte ve firmě volajícího.
     */
    public function awaitedByCard(): bool
    {
        return app(Proposals::class)->sendsReply($this->reply());
    }

    public function release(): ReleasePaper
    {
        return new ReleasePaper($this->paperId, $this->versionId);
    }

    /** Zakázka dokumentu; `null` u dokumentu bez zakázky. Volá se po {@see self::release()}, dokument tedy je. */
    public function jobId(): ?string
    {
        return Papers::kept()->find($this->paperId)?->job_id;
    }
}
