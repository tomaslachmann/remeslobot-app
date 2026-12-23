<?php

namespace App\Domain\Push;

use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\InformsOnly;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Push\Categories\PushCategories;
use Carbon\CarbonImmutable;

/**
 * Z čekajících návrhů složí jedno oznámení: telefon při víc věcech naráz zabzučí jednou se shrnutím
 * (vize 5.4 „Seskupení“). Zajímají ho zákazníci návrhů vzniklých od `$since`; za každého se počítají
 * všechny jeho čekající návrhy, takže oznámení, které na telefonu nahradí dřívější (stejný `collapseKey`),
 * říká celý stav. Nástupce nahrazené otázky je stejného zákazníka a předchůdce už nečeká, takže ho
 * oznámení nahradí a nepřibude další. Text je jako v aplikaci, včetně jména zákazníka (rozhodnutí
 * zakladatele 17. 11. 2026, „Jméno i podrobnosti“).
 *
 * - Jeden zákazník, jedna věc: jeho jméno, věta a akce kategorie, `collapseKey` zákazníka.
 * - Jeden zákazník, víc věcí: jeho jméno, počet a věty.
 * - Víc zákazníků: jedno oznámení s počtem a jmény.
 *
 * Návrh z rozhovoru uživatele s Bárou se mu nepushuje: právě je v aplikaci (rozhodnutí orchestrátora
 * 17. 11. 2026).
 */
final readonly class PushDigest
{
    private const int LINES = 3;

    private const string UNKNOWN_CUSTOMER = 'Neznámý zákazník';

    /** Nadpis souhrnu, v kterém nic nečeká, jen parťák dává vědět (#1822); doplní se jméno parťáka firmy (#457). */
    private const string INFORMED = '%s ti dává vědět';

    /** Stropy délky (znaky): obálka push je nejvýš 4 KB (APNs i FCM), i když věty a seznamy jsou neomezené. */
    private const int TITLE_MAX = 80;

    private const int LINE_MAX = 200;

    private const int BODY_MAX = 600;

    private const int ACTION_MAX = 40;

    private const int NAMES = 3;

    public function __construct(private PushCategories $categories, private ProposalSubjects $subjects, private ProposalTypes $types, private AssistantPersonas $personas) {}

    /**
     * @param  list<OpenProposal>  $waiting  čekající návrhy viditelné příjemci, od nejstaršího
     */
    public function build(array $waiting, CarbonImmutable $since, string $companyId): ?PushMessage
    {
        $own = $this->subjects->ownedBySubjectUser();
        $relevant = array_values(array_filter($waiting, fn (OpenProposal $open) => ! in_array($open->proposal->subject_type, $own, true)));
        $fresh = array_unique(array_map(self::customerKey(...), array_filter($relevant, fn (OpenProposal $open) => $open->proposal->created_at !== null && $open->proposal->created_at >= $since)));
        if ($fresh === []) {
            return null;
        }
        $groups = [];
        foreach ($relevant as $open) {
            if (in_array(self::customerKey($open), $fresh, true)) {
                $groups[self::customerKey($open)][] = $open;
            }
        }

        return count($groups) === 1 ? $this->ofCustomer(array_values($groups)[0], array_key_first($groups), $companyId) : $this->ofCustomers(array_values($groups), $companyId);
    }

    /** @param  non-empty-list<OpenProposal>  $items */
    private function ofCustomer(array $items, string $key, string $companyId): PushMessage
    {
        $first = $items[0];
        $data = array_filter(['customer_id' => $first->customer?->id, 'room_id' => $first->roomId]);
        if (count($items) === 1) {
            $category = $this->categories->get($first->proposal->type);

            $actions = array_map(fn (array $action) => ['id' => $action['id'], 'title' => self::clip($action['title'], self::ACTION_MAX)], $category->actions($first));

            return new PushMessage($this->title($first, $companyId), self::clip($category->text($first), self::BODY_MAX), $key, $first->proposal->type, $actions, [
                ...$data,
                'proposal_id' => $first->proposal->id,
                'requires_signature' => $first->proposal->requires_signature ? '1' : '0',
            ]);
        }
        $lines = array_map(fn (OpenProposal $open) => self::clip($this->categories->get($open->proposal->type)->text($open), self::LINE_MAX), array_slice($items, 0, self::LINES));

        return new PushMessage($this->title($first, $companyId), self::clip(implode("\n", [...$this->countLine($items), ...$lines]), self::BODY_MAX), $key, 'proposals', [], $data);
    }

    /** @param  list<list<OpenProposal>>  $groups */
    private function ofCustomers(array $groups, string $companyId): PushMessage
    {
        $waiting = array_sum(array_map(fn (array $items) => $this->waitingIn($items), $groups));
        $names = array_map(fn (array $items) => self::clip($this->title($items[0], $companyId), self::TITLE_MAX).' ('.count($items).')', array_slice($groups, 0, self::NAMES));
        $more = count($groups) - self::NAMES;

        return new PushMessage($waiting > 0 ? self::count($waiting) : sprintf(self::INFORMED, $this->assistantName($companyId)), self::clip(implode(', ', $names).($more > 0 ? " a další ({$more})" : ''), self::BODY_MAX), 'digest:'.$companyId, 'proposals');
    }

    private static function customerKey(OpenProposal $open): string
    {
        // Věc bez zákazníka i místnosti nepatří k žádné skupině: každá je sama za sebe.
        return $open->customer !== null ? 'customer:'.$open->customer->id : ($open->roomId !== null ? 'room:'.$open->roomId : 'proposal:'.$open->proposal->id);
    }

    /** Jméno zákazníka; místnost bez člověka je skryté číslo, věc bez místnosti nemá zákazníka vůbec. */
    private function title(OpenProposal $open, string $companyId): string
    {
        return self::clip($open->customer->display_name ?? $open->customer->short_name ?? ($open->roomId !== null ? self::UNKNOWN_CUSTOMER : $this->assistantName($companyId)), self::TITLE_MAX);
    }

    private function assistantName(string $companyId): string
    {
        return $this->personas->of($companyId)->name;
    }

    /** Zkrátí text na `$max` znaků (s výpustkou), aby se zpráva vešla do obálky push. */
    public static function clip(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1).'…' : $text;
    }

    /**
     * Řádek s počtem čekajících věcí; oznámení se nepočítají, stejně jako v aplikaci (#1822). Bez čekajících věcí žádný.
     *
     * @param  list<OpenProposal>  $items
     * @return list<string>
     */
    private function countLine(array $items): array
    {
        $waiting = $this->waitingIn($items);

        return $waiting === 0 ? [] : [self::count($waiting)];
    }

    /** @param  list<OpenProposal>  $items */
    private function waitingIn(array $items): int
    {
        return count(array_filter($items, function (OpenProposal $open): bool {
            $type = $this->types->find($open->proposal->type);

            return ! ($type instanceof InformsOnly && $type->informs($open->proposal));
        }));
    }

    /** „Čeká na tebe: 3 věci“; dvojtečka, aby sloveso nemuselo souhlasit s číslovkou. */
    private static function count(int $count): string
    {
        return 'Čeká na tebe: '.$count.' '.($count === 1 ? 'věc' : ($count <= 4 ? 'věci' : 'věcí'));
    }
}
