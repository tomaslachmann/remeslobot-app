<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\AnsweredMoneyNotes;

use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Question\Contents\CustomerNote\MoneyNotes;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Postřeh „co řemeslník odpověděl na poznámku zákazníka o penězích“ (#1522, review #2218 S1): poznámka držela připomínku
 * platby a zařazená připomínka se po ní zahodila, ať odpověděl cokoli. Jestli připomenout znovu, rozhodne Bára podle
 * jeho odpovědi; bez ní by po „ano, zaplatil“ připomněla zákazníkovi, kterému řemeslník platbu potvrdil. Že jde
 * o poznámku o penězích, říká jméno části a pravidlo {@see MoneyNotes}; řádek nese jen jeho odpověď (vlastní slova, nebo
 * hodnotu volby), zkrácenou jako zprávy složky. Slova zákazníka tu nejsou a kód odpověď nečte, jen vybírá pole.
 *
 * Poznámka visí u místnosti zákazníka, a tak ji dostane složka místnosti i složka zakázky toho zákazníka (ve
 * `settled_cards` zakázky není). Složka firmy ne: porada připomínky jednotlivých zákazníků neřeší.
 *
 * TODO(#746): eval, že po „ano, zaplatil“ Bára znovu nepřipomene a po „nezaplatil“ ano.
 *
 * @phpstan-import-type Observation from ObservationSource
 */
final readonly class AnsweredMoneyNotes implements ObservationSource
{
    public const string NAME = 'answered_customer_money_notes';

    public function __construct(private SettledCards $cards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        if ($focus['room_id'] === null) {
            return [];
        }
        $answered = MoneyNotes::answeredIn($focus['room_id'])
            ->where('settled_at', '>=', $since->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('settled_at')->orderByDesc('id');

        return array_values($this->cards->decided($answered, $limit)->reverse()->map(function (Proposal $note) use ($since, $timezone): array {
            /** @var Observation $row `at` a `ref` vždy, odpověď jen vyplněná */
            $row = [
                'at' => IsoTimeRange::instantIn($note->settled_at ?? $since, $timezone),
                'ref' => SettledCards::ref($note),
                ...array_filter(Dossier::shortened('answer', $note->answerWords()), fn (mixed $value) => $value !== null),
            ];

            return $row;
        })->all());
    }
}
