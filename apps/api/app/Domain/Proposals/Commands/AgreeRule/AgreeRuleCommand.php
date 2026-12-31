<?php

namespace App\Domain\Proposals\Commands\AgreeRule;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Commands\SettlesCrossing;
use App\Domain\Proposals\Commands\SignsByContent;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\Crossing\CrossingChoice;
use App\Domain\Rooms\Outbound\Stops\StoppedQueue;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\AgreeSignedRule;
use App\Domain\Rules\Authorization\Crossings;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Support\Memo\ScopedMemo;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Řemeslník potvrdil dohodu, kterou mu Bára navrhla z jeho věty (`propose_rule`, #261): po „ano“
 * se zapíše {@see AgreeRule} za řemeslníka, který souhlasil, s původem `sentence` a odkazem na
 * návrh. Dohoda tak vznikne jen od řemeslníka; parťák ji sám nezapíše nikdy (třída rizika „vždy
 * na potvrzení“). Nabídka z pozorování (karta `learning`, #1214) posílá původ `proposal`; jiný původ
 * než tyhle dva příkaz nezapíše.
 *
 * Nabídka doložená schválenými návrhy (`evidence`, #264: adresy karet, které řemeslník schválil za sebou) je táž karta
 * dohody s původem `proposal`; důkaz ověřil navrhovatel, karta ho řekne počtem a nese jeho adresy.
 *
 * Vynucený druh z věty nese parametry (`params`, #260 b3); druh je ověří a kanonickou větu z nich složí.
 *
 * Text karty skládá ze vstupu ({@see ComposesText}): kanonická věta, pro koho dohoda platí (jméno
 * z databáze) a u nahrazení (`supersedes`) i věta dohody, kterou nahrazuje. Karta tak nemůže říkat
 * jinou dohodu nebo jiného člověka, než jaké se zapíšou. Vstup, který by zápis odmítl (neznámý druh,
 * rozsah, na kterém druh platit nemůže, cizí člověk, nahrazení jiného rozsahu), návrh nezaloží.
 * Dohoda je firmy, ne subjektu návrhu, proto subjekt neřeší.
 *
 * Dohoda, která se kříží s jinou platnou, se na kartě zeptá, co v místě střetu platí ({@see SettlesCrossing}, #2470).
 * Po „jednej sama“ platí v tom jednom střetu ta z obou, která povoluje; po „ptej se dál“ se Bára ptá.
 *
 * Povolení peněz chce podpis zařízení ({@see AgreeRule::needsSignature()}, #1617; zakladatel 5. 11. 2026: „Obličej při
 * potvrzení a povolení (Recommended)“): podepsaný souhlas zapíše {@see AgreeSignedRule}, nepodepsaný odmítne už odpověď
 * na kartu a podruhé zápis dohody.
 */
final readonly class AgreeRuleCommand implements ComposesText, ReportsOutcome, SettlesCrossing, SignsByContent
{
    public const string NAME = 'agree_rule';

    /** Kód odmítnutí, když člověk nebo zakázka rozsahu ve firmě není: navrhovatel podle něj poradí, jak ID najít. */
    public const string SCOPE_NOT_FOUND = 'rule_scope_not_found';

    /** Karta: věta dohody, co nahradí a ukončí ({@see self::CARD_REPLACES}, {@see self::CARD_ENDS}) a pro koho platí. */
    private const string CARD = 'Mám se tím řídit? „%s“%s Platí pro: %s.';

    /** Karta nabídky doložené schváleními (#264): `%d` je počet návrhů schválených za sebou, zbytek jako {@see self::CARD}. */
    private const string CARD_PROVEN = 'Posledních %d takových návrhů jsi schválil beze změny. Mám je dělat sama? „%s“%s Platí pro: %s.';

    /** Kterou dohodu nová nahradí. */
    private const string CARD_REPLACES = ' Nahradí dohodu „%s“';

    /** Kterou odporující dohodu zápis ukončí (#260 b3, review #1431 kolo 2 S1). */
    private const string CARD_ENDS = ' Ukončí dohodu „%s“';

    public function __construct(private Actions $actions, private Crossings $crossings) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function text(array $input): ?string
    {
        try {
            $described = $this->described($input);
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }

        $changes = ($described['replaces'] === null ? '' : sprintf(self::CARD_REPLACES, $described['replaces']))
            .implode('', array_map(fn (string $sentence) => sprintf(self::CARD_ENDS, $sentence), $described['ends']));

        $proven = count(is_array($input['evidence'] ?? null) ? $input['evidence'] : []);

        $card = $proven === 0
            ? sprintf(self::CARD, $described['sentence'], $changes, $described['scope'])
            : sprintf(self::CARD_PROVEN, $proven, $described['sentence'], $changes, $described['scope']);

        return $described['note'] === null ? $card : "{$card} {$described['note']}";
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['kind', 'scope_type', 'sentence'], ['scope_id', 'supersedes', 'origin', 'params', 'ends', 'evidence'], 'invalid_payload');
        if (array_key_exists('params', $input)) {
            PayloadFields::object($input, 'params', 'invalid_payload');
        }
        // Odporující dohody, jejichž ukončení řekla karta; skládá je server z popisu, ne model (review #1431 kolo 3 S1).
        if (array_key_exists('ends', $input)) {
            PayloadFields::texts($input, 'ends', 'invalid_payload');
        }
        // Důkaz nese jen nabídka z pozorování: karta z věty řemeslníka se o schválené návrhy neopírá (#264).
        if (array_key_exists('evidence', $input)) {
            PayloadFields::texts($input, 'evidence', 'invalid_payload');
            PayloadFields::oneOf($input, 'origin', [RuleOrigin::Proposal->value], 'invalid_payload');
        }
        if (array_key_exists('origin', $input)) {
            PayloadFields::oneOf($input, 'origin', [RuleOrigin::Proposal->value], 'invalid_payload');
        }
        PayloadFields::text($input, 'kind', 'invalid_payload');
        PayloadFields::text($input, 'scope_type', 'invalid_payload');
        PayloadFields::text($input, 'sentence', 'invalid_payload');
        foreach (['scope_id', 'supersedes'] as $optional) {
            if (array_key_exists($optional, $input)) {
                PayloadFields::text($input, $optional, 'invalid_payload');
            }
        }
        try {
            $this->described($input);
        } catch (ModelNotFoundException) {
            throw new Rejection(self::SCOPE_NOT_FOUND, 'Pro koho dohoda platí, ve firmě není; pošli ID člověka nebo zakázky z výsledku jiného nástroje.');
        }
    }

    /**
     * Věta dohody, pro koho platí, kterou dohodu nahrazuje a které odporující ukončí, jak je zapíše {@see AgreeRule};
     * ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $input
     * @return array{sentence: string, scope: string, replaces: ?string, ends: list<string>, end_ids: list<string>, note: ?string}
     *
     * @throws Rejection|ModelNotFoundException
     */
    public function described(array $input): array
    {
        return self::rule($input)->describe(CompanyContext::active());
    }

    /** Bez znalosti obsahu podpis nechce; podle obsahu rozhoduje {@see self::requiresSignatureFor()}. */
    public function requiresSignature(): bool
    {
        return false;
    }

    /** Vstup, který dohodu nedá, podpis chce (fail-closed); návrh z něj stejně nevznikne ({@see self::validate()}). */
    public function requiresSignatureFor(array $input): bool
    {
        try {
            return self::rule($input)->needsSignature();
        } catch (Rejection) {
            return true;
        }
    }

    /** Ve výpisu karet jednou pro všechny otázky na tutéž kartu ({@see ScopedMemo}); vstup, který dohodu nedá, střet nemá. */
    public function crossing(array $input): ?RuleInEffect
    {
        return ScopedMemo::remember(self::class.':crossing:'.CompanyContext::active().':'.hash('xxh128', serialize($input)), function () use ($input): ?RuleInEffect {
            try {
                return $this->crossings->of(self::rule($input));
            } catch (Rejection|ModelNotFoundException) {
                return null;
            }
        });
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        // Odpověď ověřilo schválení ({@see CrossingChoice}); „ptej se dál“ dohodu nemění.
        $crosses = ($command->answer[self::ANSWER] ?? null) === self::ACT ? $command->answer[self::WITH] ?? null : null;
        $rule = self::rule($command->input, $command->proposalId, is_string($crosses) ? $crosses : null);
        $action = $command->signature === null ? $rule : AgreeSignedRule::fromApproved($command, $rule);

        return $this->actions->run($actor, $action, $command->idempotencyKey, $command->signature);
    }

    /**
     * Zprávy čekající na odeslání, které nová dohoda („nikdy nezahajuj“) zastaví (#2064, živá zkouška 34): ať Bára ví,
     * že schválená ranní zpráva neodejde, a neřekne opak.
     */
    public function outcomeNote(Result $result): ?string
    {
        return app(StoppedQueue::class)->note();
    }

    /**
     * Dohoda ze vstupu, který ověřilo {@see validate()} při vzniku návrhu, i jako část karty s víc dohodami.
     *
     * @param  array<string, mixed>  $input
     */
    public static function rule(array $input, ?string $proposalId = null, ?string $crosses = null): AgreeRule
    {
        $text = fn (string $field): ?string => is_string($input[$field] ?? null) ? $input[$field] : null;

        return new AgreeRule(
            (string) $text('kind'),
            (string) $text('scope_type'),
            $text('scope_id'),
            (string) $text('sentence'),
            $text('origin') ?? RuleOrigin::Sentence->value,
            is_array($input['params'] ?? null) ? $input['params'] : [],
            originRef: $proposalId,
            supersedes: $text('supersedes'),
            // Karta bez `ends` žádné ukončení neslíbila: zápis pak nesmí ukončit nic.
            ends: array_values(array_filter(is_array($input['ends'] ?? null) ? $input['ends'] : [], 'is_string')),
            settles: $crosses === null ? [] : [$crosses],
        );
    }
}
