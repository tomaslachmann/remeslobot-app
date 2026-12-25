<?php

namespace App\Domain\Assistant\Tools\HisWords;

use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\ToolRun;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use IntlChar;

/**
 * Jsou slova od modelu doopravdy řemeslníkova slova z tohoto tahu? Sdílí nástroje, které jeho větu zapíšou jako jeho
 * odpověď na kartu: zavření předání (`close_handoff`, #616) a odpověď na kartu větou (`answer_card`, #1604, #1809).
 * Hlídá jen, že to řekl on, ne že to patří k té kartě: to posuzuje Bára (ADR 0041).
 */
final readonly class HisWordsInTurn
{
    /** Nejkratší slova, která jde brát jako odpověď: jeden znak se v jeho zprávě najde skoro vždycky. */
    public const int MIN_LENGTH = 2;

    public const string NOT_HIS_WORDS = 'Tohle v jeho zprávě doslova není. Pošli přesně jeho slova k téhle věci; když k tomu nic neřekl, nevolej to.';

    public function __construct(private TurnSubjects $subjects, private TurnModes $modes) {}

    /**
     * Všechny jeho zprávy z tohoto tahu za sebou, ať kontrola vidí i výhradu z další zprávy; `null` = neřekl to
     * ({@see self::heard()}).
     */
    public function messages(ToolRun $run, string $said): ?string
    {
        return $this->heard($run, $said)['messages'] ?? null;
    }

    /**
     * Řekl to? `null` = ne. Jinak všechny jeho zprávy tohoto tahu za sebou a poslední z nich, ve které `$said` je: její
     * záznam (`entry_id`) a kdy ji napsal. `$said` musí být v některé z nich jako celá slova; mezery a zalomení řádků se neporovnávají doslova. Hlídá to
     * jen, že jsou to jeho slova, ne že patří k téhle věci: to posuzuje Bára (ADR 0041), proto i krátké „ne“ z jiné věty
     * projde. Čas je čas zápisu zprávy do rozhovoru (`created_at` záznamu, hodiny aplikace jako `created_at` karty):
     * karta, která vznikla až po něm, nemohla být to, na co odpovídal (#1809).
     *
     * @return array{messages: string, entry_id: string, at: CarbonImmutable}|null
     */
    public function heard(ToolRun $run, string $said): ?array
    {
        $words = Str::squish($said);
        $own = mb_strlen($words) < self::MIN_LENGTH ? [] : $this->inputs($run);
        $in = null;
        foreach ($own as $input) {
            if (self::containsWholeWords(Str::squish($input->body), $words) && ($in === null || $input->receivedAt->greaterThan($in->receivedAt))) {
                $in = $input;
            }
        }

        return $in === null ? null : ['messages' => implode("\n", array_map(fn (TurnInput $input): string => $input->body, $own)), 'entry_id' => $in->id, 'at' => $in->receivedAt];
    }

    /**
     * Jeho vstupy tohoto tahu. Po vyřízení karty kód větu za něj nepíše (výsledek od systému, #1828): co do karty sám
     * napsal nebo ťukl, jsou jeho slova; důvod neprovedení (`failed_decision`) ne. Stejný výběr dává oporu zprávě
     * zákazníkovi z jeho slov (`TradesmanSaid`, #1997).
     *
     * @return list<TurnInput>
     */
    public function inputs(ToolRun $run): array
    {
        $turn = $run->turn;
        $inputs = CompanyContext::run($turn->companyId, fn () => $this->subjects->get($turn->subjectType)
            ->inputs($turn->subjectId, $this->modes->of($turn->mode)->sources(), $turn->afterInputId, $turn->lastInputId, resume: true));

        return array_values(array_filter($inputs->items, fn (TurnInput $input): bool => $input->from !== TurnInput::FROM_FAILED_DECISION));
    }

    /**
     * Stačí jeden výskyt, který není kouskem jiného slova: dřívější uvnitř slova („nechci, ne“) nevadí.
     * Okraj se hlídá jen tam, kde jeho slova sama začínají nebo končí písmenem či číslicí: „Ne,“ v „Ne,díky“ kousek jiného slova není.
     * Poloha je v bajtech, UTF-8 se najde jen na začátku znaku.
     */
    private static function containsWholeWords(string $message, string $words): bool
    {
        $offset = 0;
        while (($at = strpos($message, $words, $offset)) !== false) {
            $before = mb_substr(substr($message, 0, $at), -1);
            $after = mb_substr(substr($message, $at + strlen($words)), 0, 1);
            $cutAtStart = self::continuesWord(mb_substr($words, 0, 1)) && self::continuesWord($before);
            $cutAtEnd = self::continuesWord(mb_substr($words, -1)) && self::continuesWord($after);
            if (! $cutAtStart && ! $cutAtEnd) {
                return true;
            }
            $offset = $at + 1;
        }

        return false;
    }

    /** Písmeno nebo číslice; patří sem i diakritika zapsaná samostatně za písmenem (rozložený Unicode). Prázdný řetězec je okraj zprávy. */
    private static function continuesWord(string $character): bool
    {
        return $character !== '' && (IntlChar::isalnum($character) === true || IntlChar::getCombiningClass($character) > 0);
    }
}
