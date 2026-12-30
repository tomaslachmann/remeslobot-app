<?php

namespace App\Domain\Proposals\Types\Approval\BanRelease;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\ReleasesBans;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Approval\Crossing\CrossingChoice;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\SaidAgreements;

/**
 * Souhlas u schválení ({@see ApprovalType}), které pouští zprávu proti dohodě: pustí jen dohody, které karta řekla. Zákaz,
 * který mezitím přibyl, řekne karta živě a souhlas nese jeho verzi; souhlas bez ní nic nepošle a karta se zeptá znovu.
 */
final readonly class BanReleaseChoice
{
    public function __construct(private CrossingChoice $crossings) {}

    /**
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     * @return list<RuleInEffect>
     */
    public function of(Proposal $proposal, ?array $stored): array
    {
        return $stored !== null && $stored[0] instanceof ReleasesBans ? $stored[0]->unseenBans($stored[1]->input, $proposal) : [];
    }

    /** @param  list<RuleInEffect>  $bans */
    public function because(array $bans): ?string
    {
        return $bans === [] ? null : ltrim(SaidAgreements::sentence($bans));
    }

    /**
     * Pole, o která se souhlas rozšíří.
     *
     * @param  list<RuleInEffect>  $bans
     * @return array<string, list<string>>
     */
    public function fields(array $bans): array
    {
        return $bans === [] ? [] : [ReleasesBans::RELEASES => array_map(fn (RuleInEffect $ban): string => (string) $ban->versionId, $bans)];
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     * @return array<string, list<string>>
     *
     * @throws Rejection `invalid_answer`, `rule_crossing_changed`
     */
    public function answer(array $answer, bool $approved, Proposal $proposal, ?array $stored): array
    {
        $given = array_key_exists(ReleasesBans::RELEASES, $answer) ? PayloadFields::texts($answer, ReleasesBans::RELEASES, 'invalid_answer') : null;
        if ($given !== null && (! $approved || $stored === null || ! $stored[0] instanceof ReleasesBans)) {
            throw new Rejection('invalid_answer', 'Takovou odpověď návrh nenabízí.');
        }
        $unseen = $approved ? $this->fields($this->of($proposal, $stored))[ReleasesBans::RELEASES] ?? [] : [];
        if (array_diff($unseen, $given ?? []) !== []) {
            throw $this->crossings->changed('neposlala', 'neposlal');
        }

        return $given === null ? [] : [ReleasesBans::RELEASES => $given];
    }
}
