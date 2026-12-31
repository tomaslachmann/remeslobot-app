<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Proposals\Allowances\CardConcern;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SendTimeOffer;
use App\Domain\Rooms\Outbound\SendTime;

/**
 * Kartu, kterou Bára založila z pokynu řemeslníka, vyřídí dohoda o samostatnosti místo něj (#1613 část C; zakladatel
 * 8. 12. 2026: „Kartu schválí dohoda (Doporučeno)“: „Bára založí stejnou kartu jako dnes a odpověď na ni zapíše dohoda
 * místo řemeslníka. Provedení, pořadí kroků a hlášení selhání zůstávají.“). Odpověď je jedna z odpovědí, které karta
 * nabízí, a zapíše se stejným rozhodnutím ({@see Decisions::answerByAgreement()}), takže příkaz karty provede
 * vykonavatel stejně jako po ťuknutí; vedle odpovědi zůstane znak, že odpověděla dohoda, ne on.
 *
 * Co dohoda schvaluje, se bere z karty, ne od volajícího (review #1858 S1): první nabízená odpověď, která je souhlasem
 * (závazná, {@see Answer::$binding}) a po které karta provede příkaz hlásící se k dohodě ({@see GrantedByAgreement}), a
 * akce, které ten příkaz provede. Brána dohod ({@see RiskPolicy::decideAction()}: povolení oblasti) musí povolit každou
 * z nich pro všechno, čeho se týká ({@see HasTargets}); akce, která to dohodám neřekne, povolení nedostane, stejně jako
 * pod stropem verdiktu. A zákazník se to musí dozvědět včas ({@see CardConcern::customerInformed()}, #2549). Žádný výchozí stav v kódu (zakladatel 5. 12. 2026: „vse je dohoda my jen
 * dodame defaulty“): karta bez takového příkazu i karta, jejíž akci dohoda nepovolí, zůstane čekat na řemeslníka
 * (`not_granted`). Kartu, která chce podpis, schválí jen podepsaná dohoda (#1617); jinak `signature_required`. Třída `FreeForUser` jako
 * odpověď větou: akce sama nic neposílá a jedná jen ten, kdo jedná za uživatele.
 */
final readonly class AnswerCardByAgreement implements Action, ConcernsNoCustomer, FreeForUser
{
    public const string NOT_GRANTED = 'not_granted';

    public function __construct(
        public string $proposalId,
        /** Čeká na výsledek karty tah, který ji založil? Říká to volající. */
        public bool $awaitedInTurn = false,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        $proposal = AggregateLookup::find(Proposal::class, $this->proposalId);
        $consent = self::consent($context->actor, $proposal) ?? throw self::notGranted();

        return Decisions::answerByAgreement($context, $proposal->id, $consent['answer'], $this->awaitedInTurn, $consent['replaces_signature']);
    }

    /**
     * Souhlas, který by na kartu `$proposal` dala dohoda místo uživatele, za kterého jedná `$actor`, nebo `null`, když
     * ho nedá: úkon nepovoluje, nebo by se o něm zákazník nedozvěděl včas ({@see CardConcern::customerInformed()}). Podpis karty nahradí, jen když ho smí nahradit povolení akce ({@see GrantReplacesSignature}); takovou akci
     * brána povolí jen podle podepsané dohody (#1617).
     *
     * @return array{answer: array<string, mixed>, replaces_signature: bool}|null
     *
     * @throws Rejection
     */
    public static function consent(Actor $actor, Proposal $proposal): ?array
    {
        $consent = self::onConsent($proposal);

        return $consent !== null && self::grants($actor, $consent['actions']) && CardConcern::customerInformed($proposal, $consent['accepted'])
            ? ['answer' => $consent['answer'], 'replaces_signature' => array_any($consent['actions'], fn (Action $action) => $action instanceof GrantReplacesSignature)]
            : null;
    }

    /**
     * Povolují dohody úkon karty `$proposal`? Bez ohledu na to, jestli by se to zákazník dozvěděl včas.
     *
     * @throws Rejection
     */
    public static function granted(Actor $actor, Proposal $proposal): bool
    {
        return self::grants($actor, self::onConsent($proposal)['actions'] ?? []);
    }

    /**
     * Povolí brána dohod uživateli, za kterého jedná `$actor`, každou z akcí `$actions`? Bez akce nepovolí nic. Jedno
     * pravidlo pro odpověď dohodou i pro toho, kdo se ptá ještě před založením karty.
     *
     * @param  list<Action>  $actions
     */
    public static function grants(Actor $actor, array $actions): bool
    {
        $policy = app(RiskPolicy::class);

        return $actions !== [] && array_all($actions, fn (Action $action) => $policy->decideAction($actor, $action)->granted);
    }

    /**
     * Souhlas, který karta `$proposal` nabízí, a akce, které by po něm provedla a o kterých rozhoduje dohoda; `null`,
     * když karta takový souhlas nemá. Čte to i řada schválení v oblasti (#264), ať „o jakou oblast na kartě jde“ má
     * jedno pravidlo. `answer` je nabízená odpověď, `accepted` její tvar, jak by se uložila.
     *
     * @return array{answer: array<string, mixed>, accepted: array<string, mixed>, actions: non-empty-list<Action>}|null
     *
     * @throws Rejection
     */
    public static function onConsent(Proposal $proposal): ?array
    {
        $type = app(ProposalTypes::class)->get($proposal->type);
        foreach ($type->answerOptions($proposal)->choices as $offered) {
            // Kdy zprávu poslat, volí jen člen: zpráva, kterou pustí dohoda, čeká na dobu zpráv vždycky ({@see SendTime}).
            $choice = array_diff_key($offered, [SendTimeOffer::ANSWER => true]);
            $accepted = $type->answer($proposal, $choice);
            // Dohoda dává jen souhlas: závazná odpověď karty, ne jiná možnost, která k příkazu vede taky.
            $actions = $accepted->binding ? self::grantedActions($proposal, $accepted->value) : [];
            if ($actions !== []) {
                return ['answer' => $choice, 'accepted' => $accepted->value, 'actions' => $actions];
            }
        }

        return null;
    }

    /**
     * Akce, které by karta po odpovědi `$answer` provedla a o kterých rozhoduje dohoda; `[]`, když po ní karta žádný
     * příkaz hlásící se k dohodě neprovede. Vyřízení se jen spočítá na kopii karty, uložená karta se nemění.
     *
     * @param  array<string, mixed>  $answer  přijatá odpověď ve tvaru, jak by se uložila
     * @return list<Action>
     *
     * @throws Rejection
     */
    private static function grantedActions(Proposal $proposal, array $answer): array
    {
        return CardConcern::grantedActions($proposal, $answer);
    }

    private static function notGranted(): Rejection
    {
        return new Rejection(self::NOT_GRANTED, 'Dohoda tenhle úkon nepovoluje, karta čeká na řemeslníka.');
    }
}
