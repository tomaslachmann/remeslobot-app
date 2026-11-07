<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence;

use App\Domain\Assistant\Modes\Tradesman\Changes\ChangesDigest;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceModel;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentencePreparation;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Company\Company;
use App\Domain\Conversation\Changes\ChangesSinceSeen;
use App\Domain\Conversation\Conversation;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Running\BudgetExhausted;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;
use App\Support\Tenancy\UserContext;
use Illuminate\Contracts\Container\Container;
use RuntimeException;

/**
 * `outcome.change_sentence`: po tazích běhu tah `tradesman` složí větu o změnách od Minule (#461)
 * stejnou přípravou jako na pozadí v aplikaci a aplikace ji pak dostane v `GET …/conversation/day`.
 * Věta, která nevznikla (platí věta z kódu), je chyba běhu. Tvrzení o větě posoudí pevný soudce
 * ({@see SentenceJudge}) nad větou a týmiž daty o změnách, ze kterých tah větu skládal
 * ({@see ChangesDigest}), i se zprávami řemeslníka, na které změny odpovídají (`tradesman_messages`,
 * #590). Totéž bez tahů kolem pouští druh `change_sentence` ({@see self::verify()}).
 *
 * ```yaml
 * change_sentence:
 *   - Věta jmenuje Janu Novákovou.
 * ```
 */
final readonly class ChangeSentenceCheck implements OutcomeCheck
{
    public function __construct(
        private Container $container,
        private Conversation $conversation,
        private ChangesSinceSeen $changes,
        private ChangesDigest $digest,
        private SentenceJudge $judge,
        private JudgmentExport $export,
    ) {}

    public function name(): string
    {
        return 'change_sentence';
    }

    public function prepare(mixed $config): PreparedOutcome
    {
        $claims = array_map(fn (mixed $claim) => Shape::string($claim, 'outcome.change_sentence'), Shape::list($config, 'outcome.change_sentence', allowEmpty: false));

        return new PreparedOutcome(fn (TurnWorld $world): array => $this->verify($world, $claims)->failures(), $this->assertSupported(...));
    }

    public function assertSupported(?string $variant = null): void
    {
        $label = $variant === null ? 'Věta o změnách' : "Věta o změnách (varianta {$variant})";
        UnsupportedModeSettings::assertEval(
            $label,
            fn () => $this->container->make(ChangeSentenceModel::class)->assertSupported(),
            $variant === null ? null : 'Vyber jiné varianty (EVAL_SENTENCE_VARIANTS, v CI sentence_variants) nebo oprav ai.evals.change_sentence_variants.',
        );
        $this->judge->assertSupported();
    }

    /**
     * Složí větu nad světem běhu, ověří, že ji aplikace dostane, a nechá posoudit tvrzení.
     *
     * @param  list<string>  $claims
     */
    public function verify(TurnWorld $world, array $claims, JudgedSentences $run = new JudgedSentences): SentenceVerdict
    {
        $member = $world->seeds->id('member', 0);
        if ($member === null) {
            $this->export->skipped('change_sentence', $world->companyId, $claims, [], [], 'not_generated');

            return SentenceVerdict::failed('`outcome.change_sentence` potřebuje řemeslníka z `fixtures.member`');
        }
        // Sestaví se až teď: model je z konfigurace (`--model`, `ai.change_sentence`) v tu chvíli.
        $sentence = $this->container->make(ChangeSentencePreparation::class)->prepare($world->companyId, $member);
        if ($sentence === null) {
            $this->export->skipped('change_sentence', $world->companyId, $claims, [], [], 'not_generated');

            return SentenceVerdict::failed('věta o změnách z tahu nevznikla, aplikace by dostala větu z kódu');
        }
        [$shown, $changes] = $world->read(fn () => UserContext::run($member, fn () => [
            $this->conversation->page()->changeSentence,
            $this->digest->of($this->changes->find($today = Company::current()->today()), $today),
        ]));

        $problems = $shown === $sentence ? [] : [sprintf('aplikace dostala jinou větu („%s“) než z tahu („%s“)', $shown, $sentence)];

        try {
            $judged = $this->judge->verdicts($world, $claims, $sentence, $changes, $run, $shown);

            return new SentenceVerdict($sentence, $changes, $problems, $judged['claims'], $judged['naturalness']);
        } catch (BudgetExhausted $e) {
            throw $e;
        } catch (RuntimeException $e) {
            // Věta zůstane ve výsledku, i když selže soudce: zaplatila se a jde přečíst.
            return new SentenceVerdict($sentence, $changes, [...$problems, "soudce selhal: {$e->getMessage()}"], []);
        }
    }
}
