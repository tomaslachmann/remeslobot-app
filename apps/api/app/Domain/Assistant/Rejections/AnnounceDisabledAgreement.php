<?php

namespace App\Domain\Assistant\Rejections;

use App\Domain\Assistant\TradesmanActs\RecentTradesmanAct;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Types\Notice\NoticeOnce;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleVersion;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Zpráva řemeslníkovi, že se dohoda po třetím zahozeném kroku sama vypnula ({@see DisableRejectedAgreement}): v jeho
 * rozhovoru s Bárou, nikdy v místnosti zákazníka (review #2090 S4). Dostane ji ten, kdo třetí krok zahodil, a když už není
 * členem, nejstarší vlastník jako porada ({@see Membership::eldestOwner()}). V noci přijde hned, jen když třetí krok právě
 * zahodil řemeslník sám ({@see RecentTradesmanAct}, #2497). Jinak (dnes jen worker po výpadku) nic nepošle a odloží se na
 * ráno ({@see QuietHours::nightOver()}, #2480). Totéž by platilo pro „ne“ od dohody; je to pojistka, dohoda dnes dává jen
 * souhlas ({@see AnswerCardByAgreement::onConsent()}). Fronta nese jen ID; komu
 * a s jakou větou, se zjistí až při odeslání. Dohoda, kterou mezitím smazal výmaz člověka, zprávu nedá, ani dohoda,
 * kterou řemeslník mezitím potvrdil znovu: zpráva by nebyla pravda. Opakování nic
 * nezdvojí, klíč je podle verze dohody. Je jen v aplikaci, na telefon nepřijde (zakladatel 31. 12. 2026, #2539: „Změna
 * chování Báry musí být dohledatelná a viditelná, ale nevyžaduje okamžité vyrušení řemeslníka.“).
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

    /** Za jak dlouho po vyčerpání pokusů začne nová řada (s). */
    private const int RETRY_LATER = 3600;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public string $companyId, public string $declinedId, public string $ruleVersionId) {}

    public function handle(NoticeOnce $notices, AssistantPersonas $personas, RulesInEffect $rules, EventLog $events, RecentTradesmanAct $acts): void
    {
        CompanyContext::run($this->companyId, function () use ($notices, $personas, $rules, $events, $acts): void {
            $now = CarbonImmutable::now();
            $declined = $events->latest(ProposalSettled::class, $this->declinedId);
            $answersTradesman = $declined !== null && $acts->caused($declined, $now);
            if (! $answersTradesman && $now->lessThan(QuietHours::nightOver(Company::current(), $now))) {
                $this->againAt($now);

                return;
            }
            $version = RuleVersion::query()->find($this->ruleVersionId);
            if ($version === null || self::agreedAgain($version, $rules)) {
                return;
            }
            $recipient = $this->recipient();
            if ($recipient !== null) {
                $notices->raise($this->companyId, ConversationSubject::NAME, $recipient, "rule-disabled-notice:{$version->id}", About::inApp(), fn (): string => $this->text($personas, $version));
            }
        });
    }

    /** Zpráva se neztratí ani po delším výpadku: zkusí se znovu později, zase jen ve dne; log nese jen ID. */
    public function failed(?Throwable $exception = null): void
    {
        Log::critical('Zprávu o samovypnuté dohodě se nepodařilo založit, zkusí se znovu.', ['company_id' => $this->companyId, 'rule_version_id' => $this->ruleVersionId]);
        CompanyContext::run($this->companyId, fn () => $this->againAt(CarbonImmutable::now()->addSeconds(self::RETRY_LATER)));
    }

    /** Nový job se svou řadou pokusů v čase `$at`, a když je to v noci, ráno. Ve firmě z kontextu. */
    private function againAt(CarbonImmutable $at): void
    {
        dispatch((new self($this->companyId, $this->declinedId, $this->ruleVersionId))->delay(QuietHours::nightOver(Company::current(), $at)));
    }

    /** Platí zase táž dohoda (druh, rozsah a věta)? Znovu potvrzená je nová dohoda, vypnutá verze zůstává vypnutá. */
    private static function agreedAgain(RuleVersion $version, RulesInEffect $rules): bool
    {
        return array_any($rules->onScope($version->kind, $version->scope_type, $version->scope_id), fn (RuleInEffect $rule): bool => $rule->sentence === $version->canonical_sentence);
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
