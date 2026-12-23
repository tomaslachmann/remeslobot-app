<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\DeclinedOffers;

use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Rejections\OfferRefusals as Declined;
use App\Domain\Proposals\Proposal;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Postřeh „co jsem nabídla a odmítl jsi“ (#1215, smyčka učení #1207 zdroj 5): karta „Mám si to pamatovat?“, na kterou
 * řemeslník odpověděl „Ne“, a zamítnutá karta dohody, kterou Bára nabídla s důkazem (#264; {@see Declined::offered()}).
 * Řádek nese slova nabídky (větu, co se měla změnit, nebo text karty dohody), druh dohody a typy rozsahů, které byly
 * na výběr; kartu pozná podle odkazu. Sleduje se měsíc ({@see Declined::MONTHS}), ne jen období složky: tak dlouho se
 * odmítnutá nabídka neopakuje. U druhu s pevným cílem to hlídá i kód ({@see Declined::refusing()}), u volné dohody to
 * pozná jen model, který tyhle řádky vidí. Karty jen ve složce, kterou se týkají (firma všechny). Text se nečte.
 *
 * @phpstan-import-type Observation from ObservationSource
 */
final readonly class DeclinedOffers implements ObservationSource
{
    public const string NAME = 'declined_offers';

    public function __construct(private SettledCards $cards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        $month = Declined::since();
        $cards = SettledCards::ofFocus($focus, $since->lt($month) ? $since : $month);
        if ($cards === null) {
            return [];
        }

        return array_values($this->cards->decided(Declined::only($cards), $limit)->reverse()->map(fn (Proposal $card): array => $this->row($card, $month, $timezone))->all());
    }

    /** @return Observation */
    private function row(Proposal $card, CarbonImmutable $month, Timezone $timezone): array
    {
        $offered = Declined::offered($card);

        /** @var Observation $row */
        $row = [
            'at' => IsoTimeRange::instantIn($card->settled_at ?? $month, $timezone),
            'ref' => SettledCards::ref($card),
            ...Dossier::shortened('change', $offered['words']),
            'rule_kind' => $offered['rule_kind'],
            'scopes' => array_values(array_filter(array_map(fn (array $scope) => $scope['scope_type'] ?? null, $offered['scopes']))),
            'result' => 'declined',
        ];

        return $row;
    }
}
