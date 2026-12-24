<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\Approval\PendingApprovals;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Čekající karty přesunů v rozhovoru řemeslníka (#1611) a termíny na nich: další zápis je převezme, zrušený svoje vezme zpět
 * ({@see CollidingMoves}).
 *
 * @phpstan-import-type Move from CollidingMoves
 */
final readonly class WaitingMoves
{
    /** U termínu, o kterém řemeslník řekl něco sám, za řádkem karty; `%s` jsou jeho slova. */
    private const string HE_SAID = ' K tomu už tu zaznělo: „%s“ Pouhé ano i tak pošle tenhle nový čas.';

    /** Totéž, když se jeho slova nepovedlo doslova najít. */
    private const string HE_SAID_SOMETHING = ' K tomuhle zákazníkovi nebo termínu už tu něco zaznělo. Pouhé ano i tak pošle tenhle nový čas.';

    public function __construct(private Proposals $proposals) {}

    /** @return list<Proposal> čekající karty přesunů v rozhovoru řemeslníka, od nejstarší */
    public function of(AssistantTurn $turn): array
    {
        return CompanyContext::run($turn->companyId, fn (): array => array_values(
            PendingApprovals::ofCommand(app(TurnSubjects::class)->proposalSubjectOf($turn), MoveAppointmentsCommand::NAME, [])->all(),
        ));
    }

    /** @param  array<Proposal>  $cards */
    public function withdraw(ToolRun $run, array $cards): void
    {
        foreach ($cards as $card) {
            $this->proposals->withdraw($run->actor(), $card->id, "{$run->idempotencyKey}:replaces:{$card->id}");
        }
    }

    /**
     * Rozhoduje o některé z karet jen řemeslník ({@see CommandCall::$askedDespiteAgreement})?
     *
     * @param  list<Proposal>  $cards
     */
    public static function tradesmanDecides(array $cards): bool
    {
        return array_any($cards, fn (Proposal $card): bool => data_get($card->payload, 'command.'.CommandCall::ASKED_DESPITE_AGREEMENT) === true);
    }

    /**
     * Karty z `$cards`, o kterých v tahu `$turn` ještě smí rozhodnout dohoda: založil je tenhle tah a nerozhoduje o nich
     * jen řemeslník (čekají na další zápis téže odpovědi, {@see MovesByAgreement::held()}, nebo je dohoda nepovolila).
     * Karta z dřívějšího tahu čeká na něj.
     *
     * @param  list<Proposal>  $cards
     * @return list<Proposal>
     */
    public static function byAgreement(AssistantTurn $turn, array $cards): array
    {
        return array_values(array_filter($cards, fn (Proposal $card): bool => $card->turn_id === $turn->id && ! self::tradesmanDecides([$card])));
    }

    /**
     * @param  list<Proposal>  $cards
     * @return list<array<string, mixed>>
     */
    public static function itemsOf(array $cards): array
    {
        /** @var list<array<string, mixed>> */
        return array_merge(...array_map(fn (Proposal $card): array => (array) data_get($card->payload, 'command.input.items'), $cards));
    }

    /**
     * Termíny z položek čekající karty ({@see MoveAppointmentsCommand::item()}) pro nový výpočet časů.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array<string, Move>
     */
    public static function moves(array $items): array
    {
        $moves = [];
        foreach ($items as $item) {
            /** @var array{customer: string|null, job: string, entry_id: string, after: string, his_words?: string, propose: array{appointment_id: string, previous_parts: non-empty-list<array{starts_at: string}>}} $item */
            $id = $item['propose']['appointment_id'];
            $moves[$id] = [
                'appointment_id' => $id, 'customer' => $item['customer'], 'job' => $item['job'], 'entry_id' => $item['entry_id'],
                'start' => CarbonImmutable::parse($item['propose']['previous_parts'][0]['starts_at']), 'after' => CarbonImmutable::parse($item['after']),
                ...array_intersect_key($item, [MoveAppointmentsCommand::HIS_WORDS => true]),
            ];
        }

        return $moves;
    }

    /**
     * Řádek o jedné položce karty ({@see MoveAppointmentsCommand::item()}): kdo, kdy má termín teď, jaký čas mu Bára navrhne
     * a co mu napíše, u zákazníka, o kterém řekl řemeslník něco sám, i co ({@see MoveAppointmentsCommand::HIS_WORDS});
     * s `$sent` totéž jako hotová věc, když kartu vyřídila dohoda. Jedno místo pro kartu i pro výsledek zápisu
     * ({@see MoveResult}).
     *
     * @param  array<string, mixed>  $item
     */
    public static function row(array $item, Timezone $timezone, bool $sent = false): string
    {
        $text = fn (string $key): string => is_string($value = data_get($item, $key)) ? $value : '';
        [$who, $was] = self::appointment($item, $timezone);
        $new = SpokenTime::of(CarbonImmutable::parse($text('propose.parts.0.starts_at')), $timezone);
        [$offer, $message] = $sent ? ['navrhla jsem', 'Zpráva'] : ['navrhnu', 'Napíšu'];

        $said = $sent ? null : $item[MoveAppointmentsCommand::HIS_WORDS] ?? null;
        $note = match ($said) {
            null => '',
            '' => self::HE_SAID_SOMETHING,
            default => sprintf(self::HE_SAID, $text(MoveAppointmentsCommand::HIS_WORDS)),
        };

        return "{$who}: teď {$was}, {$offer} {$new}. {$message}: „{$text('message.text')}“{$note}";
    }

    /**
     * Zákazník se zakázkou a domluvený čas termínu z položky karty slovy.
     *
     * @param  array<string, mixed>  $item
     * @return array{string, string}
     */
    public static function appointment(array $item, Timezone $timezone): array
    {
        $text = fn (string $key, string $missing = ''): string => is_string($value = data_get($item, $key)) ? $value : $missing;

        return [$text('customer', 'zákazník beze jména')." ({$text('job')})", SpokenTime::of(CarbonImmutable::parse($text('propose.previous_parts.0.starts_at')), $timezone)];
    }

    /** Zasahuje některá z částí `$parts` (z obsahu karty) do času `$range`? */
    public static function within(mixed $parts, TimeRange $range): bool
    {
        return array_any(IsoTimeRange::listFromFields($parts) ?? [], fn (TimeRange $part): bool => $part->start < $range->end && $part->end > $range->start);
    }
}
