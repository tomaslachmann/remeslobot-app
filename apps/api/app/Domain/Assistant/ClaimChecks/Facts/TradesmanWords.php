<?php

namespace App\Domain\Assistant\ClaimChecks\Facts;

use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RelayedAnswerType;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Podklad kontroly {@see ClaimCheck::TRADESMAN_WORDS} z odpovědi řemeslníka na kartu (#731, #1281): co řekl (`said`),
 * celá jeho zpráva z rozhovoru (`message`) a otázka, na kterou odpovídal (`question`, znění pro člověka bez pokynů pro
 * Báru, #1235); „Ano“ samo nic neříká. Jedno složení pro každý zdroj tahu, který slova řemeslníka předává zákazníkovi:
 * navazující tah v rozhovoru i myslící tah po odpovědi na svou kartu. Kterou kartu tah předává, ví zdroj.
 */
final readonly class TradesmanWords
{
    /** Kolik dní kalendáře má čas jeho slov pro kontrolu ({@see week()}): ten den a sedm dní po něm. */
    public const int CHECK_DAYS = 8;

    public function __construct(private ProposalTypes $types) {}

    /**
     * Podklad z odpovědi na kartu `$proposal`; `null`, když karta slova řemeslníka nenese (nezodpovězená, zmizela).
     *
     * @return array{kind: string, content: array<string, mixed>}|null
     */
    public function of(?Proposal $proposal): ?array
    {
        $said = $proposal?->answerWords();
        if ($proposal === null || $said === null) {
            return null;
        }
        $message = $proposal->answerMessage();
        $question = $this->plainQuestion($proposal);

        return ['kind' => ClaimCheck::TRADESMAN_WORDS, 'content' => ['said' => $said, ...($message === null ? [] : ['message' => $message]), ...($question === null ? [] : ['question' => $question])]];
    }

    /**
     * Totéž s tím, kdy řemeslník odpověděl (`answered`: datum, den v týdnu a čas v pásmu firmy), pro zprávu, která
     * neodchází hned (review #1350 S1): zahajovaná zpráva z myšlení může čekat na okno zpráv do rána a „přijedu zítra“
     * by zákazník četl o den později. Kód jeho slova nečte ani nepřepočítává (ADR 0041): relativní den převede na
     * konkrétní model a kontrola převod posoudí podle času odpovědi. Čte v pásmu firmy z `CompanyContext::run()` volajícího.
     *
     * @return array{kind: string, content: array<string, mixed>}|null
     */
    public function dated(?Proposal $proposal): ?array
    {
        $words = $this->of($proposal);
        $answered = $proposal === null ? null : self::answered($proposal, TurnClock::timezone());

        return $words === null || $answered === null ? $words : [...$words, 'content' => [...$words['content'], 'answered' => $answered]];
    }

    /**
     * Kdy řemeslník na kartu odpověděl, v pásmu `$timezone`: datum, den v týdnu česky a čas; `null`, když neodpověděl.
     * Jedna hodnota pro kontrolu ({@see dated()}) i pro model, který zprávu píše (složka, `settled_cards`): podle ní
     * model převede „zítra“ na den a kontrola převod posoudí (review #1350 L1).
     *
     * @return array{date: string, weekday: string, time: string}|null
     */
    public static function answered(Proposal $proposal, Timezone $timezone): ?array
    {
        return $proposal->answered_at === null ? null : self::moment($proposal->answered_at, $timezone);
    }

    /**
     * Chvíle `$at`, kdy řemeslník něco řekl, v pásmu `$timezone`: datum, den v týdnu česky a čas. Jeden tvar pro odpověď
     * na kartu ({@see answered()}) i pro jeho zprávu v rozhovoru (`TradesmanSaid`, #1997).
     *
     * @return array{date: string, weekday: string, time: string}
     */
    public static function moment(CarbonInterface $at, Timezone $timezone): array
    {
        $local = CarbonImmutable::instance($at)->setTimezone($timezone->name);

        return ['date' => $local->format('Y-m-d'), 'weekday' => TurnClock::weekday($local), 'time' => $local->format('H:i')];
    }

    /**
     * Chvíle `$at` ({@see moment()}) s kalendářem dnů od toho dne včetně ({@see TurnClock::calendar()}, prvních
     * {@see CHECK_DAYS}): kontrola zprávy na jeho pokyn čas, který Bára vybrala z jeho slov („zítra“, „v pátek“), najde
     * v seznamu a dny sama nepočítá (#2064). Jen data, jeho slova kód nečte (ADR 0041).
     *
     * @return array{date: string, weekday: string, time: string, calendar: list<array{date: string, weekday: string, week: string}>}
     */
    public static function week(CarbonInterface $at, Timezone $timezone): array
    {
        $local = CarbonImmutable::instance($at)->setTimezone($timezone->name);

        return [...self::moment($at, $timezone), 'calendar' => array_slice(TurnClock::calendar($local), 0, self::CHECK_DAYS)];
    }

    /** Na co se Bára ptala, jak to říká obsah karty ({@see RelayedAnswerType::plainQuestion()}); předání svou otázku nemá. */
    private function plainQuestion(Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof RelayedAnswerType ? $type->plainQuestion($proposal) : null;
    }
}
