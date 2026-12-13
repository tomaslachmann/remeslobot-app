<?php

namespace App\Domain\Proposals\CardLines;

use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Result;

/**
 * Výsledek úpravy položek z karty ({@see CardLineEditor}): nová verze konceptu a karta, která čekající nahradila
 * (`null`, když koncept teď vystavit nejde: karta nevznikne a důvody jsou v `$blockers`), nebo neúspěch zápisu
 * (`$failed`) s akcí, ze které vzešel, ať API pozná zastaralou verzi (409) od odmítnutí (422).
 */
final readonly class RevisedCard
{
    /**
     * @param  list<array{code: string, reason: string}>  $blockers
     */
    private function __construct(
        public ExpectsVersion $action,
        public ?Result $failed,
        public int $version,
        public ?string $proposalId,
        public array $blockers,
    ) {}

    /** Zápis neprošel: zastaralá verze nebo odmítnutí akce `$action`. */
    public static function failed(ExpectsVersion $action, Result $result): self
    {
        return new self($action, $result, (int) $action->expectedVersion, null, []);
    }

    /**
     * Koncept ve verzi `$version`; karta `$proposalId`, nebo žádná, když vystavení brání `$blockers`.
     *
     * @param  list<array{code: string, reason: string}>  $blockers
     */
    public static function revised(ExpectsVersion $action, int $version, ?string $proposalId, array $blockers = []): self
    {
        return new self($action, null, $version, $proposalId, $blockers);
    }
}
