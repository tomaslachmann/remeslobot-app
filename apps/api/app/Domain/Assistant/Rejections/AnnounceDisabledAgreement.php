<?php

namespace App\Domain\Assistant\Rejections;

use App\Domain\Company\Membership;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use App\Domain\Rules\RuleVersion;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Zpráva řemeslníkovi, že se dohoda po třetím zahozeném kroku sama vypnula ({@see DisableRejectedAgreement}): v jeho
 * rozhovoru s Bárou, nikdy v místnosti zákazníka (review #2090 S4). Dostane ji ten, kdo třetí krok zahodil, a když už není
 * členem, nejstarší vlastník jako porada ({@see Membership::eldestOwner()}). Ve dne běží hned, v noci čeká ve frontě na
 * ráno (#2480). Fronta nese jen ID; komu a s jakou větou, se zjistí až při odeslání. Dohoda, kterou mezitím smazal výmaz
 * člověka, zprávu nedá. Opakování nic nezdvojí, klíč je podle verze dohody.
 */
final class AnnounceDisabledAgreement implements ShouldQueue
{
    use Queueable;

    /** Zpráva řemeslníkovi; [ženský, mužský tvar Báry] × [tyká, vyká], `%s` je věta dohody. TODO(#746): text bez evalu. */
    public const array TEXT = [
        ['Přestávám se řídit dohodou „%s“: co jsem podle ní třikrát po sobě navrhla, ani jednou se ti nehodilo. Když ji budeš chtít zpátky, stačí říct.',
            'Přestávám se řídit dohodou „%s“: co jsem podle ní třikrát po sobě navrhla, ani jednou se vám nehodilo. Když ji budete chtít zpátky, stačí říct.'],
        ['Přestávám se řídit dohodou „%s“: co jsem podle ní třikrát po sobě navrhl, ani jednou se ti nehodilo. Když ji budeš chtít zpátky, stačí říct.',
            'Přestávám se řídit dohodou „%s“: co jsem podle ní třikrát po sobě navrhl, ani jednou se vám nehodilo. Když ji budete chtít zpátky, stačí říct.'],
    ];

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public string $companyId, public string $declinedId, public string $ruleVersionId) {}

    public function handle(NoticeOnce $notices, AssistantPersonas $personas): void
    {
        CompanyContext::run($this->companyId, function () use ($notices, $personas): void {
            $version = RuleVersion::query()->find($this->ruleVersionId);
            $recipient = $this->recipient();
            if ($version !== null && $recipient !== null) {
                $notices->raise($this->companyId, ConversationSubject::NAME, $recipient, "rule-disabled-notice:{$version->id}", fn (): string => $this->text($personas, $version));
            }
        });
    }

    /** Čí rozhovor zprávu dostane: kdo třetí krok zahodil, jinak nejstarší vlastník; firma bez člena nikoho nemá. */
    private function recipient(): ?string
    {
        $declinedBy = Proposal::query()->find($this->declinedId)?->answered_by;
        $decider = $declinedBy === null ? null : Membership::activeFor($declinedBy)?->user_id;

        return is_string($decider) ? strtolower($decider) : Membership::eldestOwner($this->companyId);
    }

    private function text(AssistantPersonas $personas, RuleVersion $version): string
    {
        $persona = $personas->of($this->companyId);
        $text = $persona->tradesmanAddress->pick($persona->gender->pick(self::TEXT[0][0], self::TEXT[1][0]), $persona->gender->pick(self::TEXT[0][1], self::TEXT[1][1]));

        return sprintf($text, rtrim($version->canonical_sentence, '.'));
    }
}
