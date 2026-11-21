<?php

namespace App\Domain\Assistant\Context\Dossier;

use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Jak řemeslník vyřídil karty k subjektu (#1178, rozhodnutí orchestrátora 21. 11. 2026 při review #1258): co Bára
 * navrhla, co odpověděl a jak to dopadlo. Myšlení, které probudila odpověď na jeho otázku, tu odpověď najde tady,
 * podnět sám nese jen odkaz na událost. Jen to, co je pro myšlení nové, aby složka zůstala malá:
 * - kartu musel vyřídit člověk ({@see CardConversation::decider()}, stejné pravidlo jako u podnětu ze stažení); co
 *   stáhla Bára nebo kód, řemeslník nerozhodl;
 * - karta, která do místnosti dala zprávu ({@see ApprovedMessages}), je ve složce jako zpráva se stavem;
 * - zamítnuté karty zůstávají, opírá se o ně paměť zahozených návrhů (#228).
 *
 * Znění a odpověď dá {@see ProposalWording} stejně jako výtahu v historii rozhovoru, zkrácené jako zprávy složky.
 * Odpověď kolegy na kartu z cizího rozhovoru tu je: složka je pohled firmy, ne vlastníka rozhovoru (pravidlo
 * #1177 L3-2 je rozhodnutí orchestrátora pro historii rozhovoru, ne zakladatele). Kód text nečte, jen vybírá pole.
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * TODO(#746): eval, že Hlídač po odpovědi na svou otázku s ní počítá a neptá se znovu.
 */
final readonly class DossierSettledCards
{
    /** Nejvýš tolik karet: myšlení potřebuje to poslední, ne celou historii. */
    public const int LIMIT = 10;

    public function __construct(private ProposalWording $wording, private CardConversation $cards, private ApprovedMessages $messages) {}

    /**
     * Karty subjektu `$subject` pod kterýmkoli z `$subjectIds` (spojená místa) vyřízené od `$since`, nejvýš
     * {@see self::LIMIT} nejnovějších, od nejstarší. Subjekt, nad kterým návrhy nejsou, nemá nic.
     *
     * @param  list<string>  $subjectIds
     * @return list<array<string, mixed>>
     */
    public function of(?SubjectRef $subject, array $subjectIds, CarbonImmutable $since, Timezone $timezone): array
    {
        if ($subject === null) {
            return [];
        }
        /** @var Collection<int, Proposal> $settled */
        $settled = Proposal::query()
            ->where('subject_type', $subject->type)->whereIn('subject_id', $subjectIds)
            ->where('settled_at', '>=', $since->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('settled_at')->orderByDesc('id')
            ->get()->toBase();
        $messaged = $this->messages->ofProposals(array_values($settled->map(fn (Proposal $card) => $card->id)->all()));
        $shown = $settled
            ->filter(fn (Proposal $card) => ! isset($messaged[$card->id]) && $this->cards->decider($card) !== null)
            ->take(self::LIMIT)->reverse();

        return array_values($shown->map(fn (Proposal $card): array => array_filter([
            'id' => $card->id,
            'type' => $card->type,
            'settled_at' => IsoTimeRange::instantIn($card->settled_at ?? $since, $timezone),
            ...self::shortened('text', $this->wording->of($card)),
            ...self::shortened('answer', $this->wording->answer($card)),
            'result' => $card->outcome?->value,
        ], fn (mixed $value) => $value !== null))->all());
    }

    /**
     * Pole `$key` zkrácené jako zprávy složky ({@see Dossier::BODY_LENGTH}) s příznakem `{$key}_truncated`; sdílí ho
     * postřehy (#1216).
     *
     * @return array<string, string|true|null>
     */
    public static function shortened(string $key, ?string $text): array
    {
        $short = $text === null ? null : CustomerMessages::shortened($text, Dossier::BODY_LENGTH);

        return [$key => $short, ...($short === $text ? [] : ["{$key}_truncated" => true])];
    }
}
