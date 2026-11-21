<?php

namespace App\Domain\Assistant\Context\Dossier\Cards;

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\DossierSettledCards;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Rejections\RejectionStreak;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Jedno čtení vyřízených karet pro složku a myšlení (#1216, review S2): `settled_cards` ({@see DossierSettledCards}),
 * postřehy nad kartami i řada zahozených návrhů ({@see RejectionStreak}, #228) berou dotaz, pravidlo „vyřídil člověk“
 * a zkrácení textu odsud. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * @phpstan-import-type Focus from DossierSubject
 */
final readonly class SettledCards
{
    /**
     * Druh v odkazu na kartu (`proposals/<uuid>`): jen odkaz pro poznání téže karty, ne adresa záznamu, kterou by
     * šlo přečíst (karty v registru druhů záznamů nejsou).
     *
     * TODO(#1214): důkaz nabídky potřebuje čitelnou adresu karty, kterou kód ověří a přečte.
     */
    public const string REF_KIND = 'proposals';

    /** Po tolika kartách se ověří, kdo je vyřídil: jeden dotaz na stažení za dávku, ne na kartu. */
    private const int CHUNK = 50;

    public function __construct(private CardConversation $cards) {}

    /**
     * Karty subjektu pod kterýmkoli z `$subjectIds` (spojená místa), vyřízené od `$since` (bez něj všechny), nejnovější první.
     *
     * @param  list<string>  $subjectIds
     * @return Builder<Proposal>
     */
    public static function ofSubject(SubjectRef $subject, array $subjectIds, ?CarbonImmutable $since = null): Builder
    {
        return self::settled($since)->where('subject_type', $subject->type)->whereIn('subject_id', $subjectIds);
    }

    /**
     * Všechny karty firmy vyřízené od `$since`, nejnovější první.
     *
     * @return Builder<Proposal>
     */
    public static function ofCompany(CarbonImmutable $since): Builder
    {
        return self::settled($since);
    }

    /**
     * Karty ohniska složky od `$since`: u firmy (`company_wide`, porada) všechny karty firmy, jinak karty jejího subjektu;
     * `null`, když se karty subjektu netýkají.
     *
     * @param  Focus  $focus
     * @return Builder<Proposal>|null
     */
    public static function ofFocus(array $focus, CarbonImmutable $since): ?Builder
    {
        if (($focus['company_wide'] ?? false) === true) {
            return self::ofCompany($since);
        }

        return $focus['proposal_subject'] === null ? null : self::ofSubject($focus['proposal_subject'], $focus['subject_ids'], $since);
    }

    /**
     * Karty dotazu `$cards`, které vyřídil člověk ({@see CardConversation::deciders()}), a z nich jen ty, které propustí
     * `$keep` (dostane celou dávku, ať může číst dávkově); nejvýš `$limit` v pořadí dotazu. Prochází po dávkách, takže
     * nenačte víc karet, než potřebuje. Co stáhla Bára nebo kód, člověk nerozhodl; kartu staženou přes odkaz zákazníka
     * ano.
     *
     * @param  Builder<Proposal>  $cards
     * @param  (Closure(Collection<int, Proposal>): Collection<int, Proposal>)|null  $keep
     * @return Collection<int, Proposal>
     */
    public function decided(Builder $cards, int $limit, ?Closure $keep = null): Collection
    {
        $kept = new Collection;
        foreach ($cards->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            /** @var list<Proposal> $batch */
            $batch = array_values($chunk->all());
            $deciders = $this->cards->deciders($batch);
            $decided = (new Collection($batch))->filter(fn (Proposal $card) => $deciders[$card->id] !== null)->values();
            $kept = $kept->concat($keep === null ? $decided : $keep($decided));
            if ($kept->count() >= $limit) {
                break;
            }
        }

        return $kept->take($limit)->values();
    }

    /** Odkaz na kartu v řádku postřehu ({@see self::REF_KIND}). */
    public static function ref(Proposal $card): string
    {
        return (new RecordAddress(self::REF_KIND, $card->id))->toString();
    }

    /**
     * Pole `$key` zkrácené jako zprávy složky ({@see Dossier::BODY_LENGTH}) s příznakem `{$key}_truncated`.
     *
     * @return array<string, string|true|null>
     */
    public static function shortened(string $key, ?string $text): array
    {
        $short = $text === null ? null : CustomerMessages::shortened($text, Dossier::BODY_LENGTH);

        return [$key => $short, ...($short === $text ? [] : ["{$key}_truncated" => true])];
    }

    /** @return Builder<Proposal> */
    private static function settled(?CarbonImmutable $since): Builder
    {
        return Proposal::query()
            ->whereNotNull('settled_at')
            ->when($since !== null, fn (Builder $query) => $query->where('settled_at', '>=', $since?->format('Y-m-d H:i:s.uP')))
            ->orderByDesc('settled_at')->orderByDesc('id');
    }
}
