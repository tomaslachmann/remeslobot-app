<?php

namespace App\Domain\Evals\Kinds\ChangeSentence;

/**
 * Co jde o větě ověřit kódem nad známými daty: délka, kolik jmen z případu obsahuje a kolik věcí
 * říká, že čeká. Jen pro eval, v produkci větě rozumí model (ADR 0041). Jméno se hledá podle
 * kmene z případu (`Novák` najde i „Novákové“), počet za „pro tebe“ / „pro vás“.
 */
final readonly class SentenceFacts
{
    private const array NUMBERS = ['jeden' => 1, 'jedna' => 1, 'jedno' => 1, 'dva' => 2, 'dvě' => 2, 'tři' => 3, 'čtyři' => 4, 'pět' => 5, 'šest' => 6, 'sedm' => 7, 'osm' => 8, 'devět' => 9, 'deset' => 10];

    private const int MAX_PEOPLE = 2;

    /**
     * @param  list<string>  $names  kmeny jmen, která věta obsahuje
     * @param  int|null  $waitingSaid  součet počtů za „pro tebe“; `null` = počet neříká („Pro tebe otázka: …“)
     */
    public function __construct(
        public int $length,
        public array $names,
        public bool $mentionsWaiting,
        public ?int $waitingSaid,
    ) {}

    /** @param  list<string>  $stems */
    public static function of(string $sentence, array $stems): self
    {
        $found = array_values(array_filter($stems, fn (string $stem) => preg_match('/(?<!\p{L})'.preg_quote($stem, '/').'\p{L}*/u', $sentence) === 1));
        // „Pro tebe nic nečeká“ je pravdivé „nic“, ne zmínka o čekajících věcech.
        $denied = preg_match('/(?<!\p{L})nic (?:pro|na) (?:tebe|vás)(?!\p{L})|(?<!\p{L})(?:pro|na) (?:tebe|vás) (?:zatím |teď |tu )?(?:nic|nečeká)(?!\p{L})/ui', $sentence) === 1;
        $mentions = ! $denied && preg_match('/(?<!\p{L})(?:pro|na) (?:tebe|vás)(?!\p{L})(.*)$/uis', $sentence, $match) === 1;

        return new self(mb_strlen($sentence), $found, $mentions, $mentions && isset($match[1]) ? self::total($match[1]) : null);
    }

    /**
     * @return list<string>
     */
    public function failures(int $waitingTotal): array
    {
        $failures = count($this->names) > self::MAX_PEOPLE ? [sprintf('kód: věta jmenuje %d lidí (%s), smí nejvýš %d', count($this->names), implode(', ', $this->names), self::MAX_PEOPLE)] : [];
        if ($waitingTotal > 0 && ! $this->mentionsWaiting) {
            $failures[] = "kód: věta neříká, že na řemeslníka čeká {$waitingTotal} věcí";
        }
        if ($waitingTotal === 0 && $this->mentionsWaiting) {
            $failures[] = 'kód: věta říká, že něco čeká, a nic nečeká';
        }
        if ($this->waitingSaid !== null && $this->waitingSaid !== $waitingTotal) {
            $failures[] = "kód: věta říká {$this->waitingSaid} čekajících věcí, čeká jich {$waitingTotal}";
        }

        return $failures;
    }

    private static function total(string $text): ?int
    {
        // Data a časy („8. 11.“, „9:00“) nejsou počty věcí.
        preg_match_all('/\d+|\p{L}+/u', (string) preg_replace('/\d+\.|\d+:\d+/u', ' ', mb_strtolower($text)), $words);
        $numbers = array_map(fn (string $word) => ctype_digit($word) ? (int) $word : (self::NUMBERS[$word] ?? null), $words[0]);
        $numbers = array_filter($numbers, fn (?int $number) => $number !== null);

        return $numbers === [] ? null : array_sum($numbers);
    }
}
