<?php

namespace App\Domain\Proposals\Allowances;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\SendTimeOffer;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\AreaGrants;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\SaidAgreements;
use App\Support\Memo\ScopedMemo;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * „Příště se neptat“ přímo na kartě (#488; zakladatel 5. 11. 2026: „mít takový to potvrzovaci tlačítko s dropdownem napravo,
 * kde bude přístě se neptat“). Souhlas nabídne ještě jednou s polem {@see Answer::ALLOW}
 * (`{"decision": "approve", "allow": {"area": "appointments", "for": "customer"}}`): řemeslník tím kartu potvrdí a zároveň
 * povolí celou oblast u jejího zákazníka (`customer`), nebo u všech (`everyone`).
 *
 * Karta, na kterou se Bára ptá kvůli střetu dvou dohod ({@see CardStanding}, #2537), nabídne jen zákazníka, i u šablony,
 * která jinak volbu nemá: přijatá dohoda platí i v tom střetu. Žádná karta nenabídne povolení, po kterém by se Bára na
 * tentýž úkon ptala dál ({@see AreaGrants::lets()}).
 *
 * Volbu má jen odpověď, po které karta provede příkaz s oblastí. Oblast a zákazníka říká {@see CardConcern}: povolení
 * dostane zákazník, na kterého míří úkon, ne místnost karty. Volbu nemá karta, jejíž úkony míří na víc zákazníků nebo na
 * jiného, než u kterého čeká, ani otázka, na kterou se Bára ptá i s dohodou (srážka). Pro koho
 * povolit jde, říkají dohody ({@see AreaGrants}). Karta, která chce podpis zařízení, volbu nemá nikdy (zakladatel
 * 5. 11. 2026: „Peníze jen v nastavení (Recommended)“). Ukončí-li povolení jinou dohodu („zeptej se“ o potvrzení přijetí),
 * volba nese její větu a karta ji řekne; bez ní se povolení nezapíše. Volby jsou jen ve výpisu pro aplikaci, Bára je nevidí a za uživatele je poslat nemůže.
 *
 * @phpstan-type Target array{concern: CardConcern|null, entity: EntityRef|null, acts: list<Act>}
 */
final readonly class CardAllowances
{
    private const string AREA = 'area';

    private const string FOR = 'for';

    /** Věty dohod, které povolení ukončí; jen když nějaké jsou. */
    private const string ENDS = 'ends';

    public function __construct(private AreaGrants $grants, private ProposalSubjects $subjects) {}

    /**
     * Odpovědi karty `$proposal`, která čeká u zákazníka `$personId`, rozšířené o volby s povolením, za ostatními. Dohody
     * téhož zákazníka se v jednom běhu {@see ScopedMemo} čtou jednou pro všechny jeho karty.
     */
    public function extend(Proposal $proposal, AnswerOptions $options, ?string $personId): AnswerOptions
    {
        $allowing = [];
        foreach ($options->choices as $choice) {
            $target = $this->target($proposal, $choice, $personId);
            if ($target === null) {
                continue;
            }
            foreach (ScopedMemo::remember(self::class.':'.hash('xxh128', serialize([$target['concern']?->area, $target['concern']?->topic, $target['entity'], $target['acts']])), fn (): array => $this->offered($target, self::standing($target['acts']), $proposal->id)) as $allow) {
                $allowing[] = [...$choice, Answer::ALLOW => $allow];
            }
        }

        return new AnswerOptions([...$options->choices, ...$allowing], $options->freeTextField, $options->sendTime, $options->because);
    }

    /**
     * Věta, proč se Bára na kartu `$proposal` ptá, i když úkon povolený má: u některé z odpovědí `$options` se kříží dvě
     * dohody, nebo zákazníkům podle dohody sama nepíše nikdy a zpráva by neodešla (#2550). Jinak `null`.
     */
    public function because(Proposal $proposal, AnswerOptions $options): ?string
    {
        foreach ($options->choices as $choice) {
            $because = self::standing(self::acts($proposal, $choice) ?? [])->because;
            if ($because !== null) {
                return $because;
            }
        }
        $agreement = $options->sendTime !== null && $options->sendTime->opensAt === null ? InitiationWindow::agreement() : null;

        return $agreement !== null && array_any($options->choices, fn (array $choice): bool => self::letsAct($proposal, $choice)) ? ltrim(SaidAgreements::sentence([$agreement])) : null;
    }

    /**
     * Nechaly by dohody Báru provést úkon karty po odpovědi `$answer` bez ptaní? Úkon bez oblasti dohodou povolit nejde,
     * takže u něj se Bára ptá z jiného důvodu.
     *
     * @param  array<string, mixed>  $answer
     */
    private static function letsAct(Proposal $proposal, array $answer): bool
    {
        $acts = self::acts($proposal, $answer) ?? [];

        return $acts !== [] && array_all($acts, fn (Act $act): bool => $act->area !== null) && self::standing($acts)->allowed;
    }

    /**
     * Dohoda, kterou přijatá odpověď `$answer` s volbou `$allow` povoluje, spočítaná znovu podle dnešního stavu. Volba nese
     * i oblast, kterou řemeslník na kartě viděl: jiná se nezapíše. Když totéž povolení mezitím už platí (třeba z jiné
     * jeho karty), karta se potvrdí a dohoda se podruhé nezapíše (`rule` je `null`).
     *
     * @param  array<string, mixed>  $answer  přijatá odpověď bez volby
     * @param  array<string, mixed>  $allow  volba, jak přišla
     * @return array{rule: AgreeRule|null, allowed: array{area: string, for: string}}
     *
     * @throws Rejection `invalid_answer`, `allow_not_offered`
     */
    public function chosen(ActionContext $context, Proposal $proposal, array $answer, array $allow): array
    {
        PayloadFields::only($allow, [self::AREA, self::FOR], [self::ENDS], 'invalid_answer');
        $area = PayloadFields::text($allow, self::AREA, 'invalid_answer');
        $for = PayloadFields::oneOf($allow, self::FOR, [AreaGrants::CUSTOMER, AreaGrants::EVERYONE], 'invalid_answer');
        $told = array_key_exists(self::ENDS, $allow) ? PayloadFields::texts($allow, self::ENDS, 'invalid_answer') : [];
        $target = $this->target($proposal, $answer, $this->subjects->get($proposal->subject_type)->customerId($proposal->subject_id));
        if ($target === null) {
            throw self::notOffered();
        }
        $this->grants->lock($context, $for, $target['entity']);
        // Až pod zámkem: střet, který karta ukazovala, mohl mezitím zmizet.
        $standing = self::standing($target['acts']);
        if (self::areaOf($target, $standing) !== $area) {
            throw self::notOffered();
        }
        $allowed = [self::AREA => $area, self::FOR => $for];
        if ($standing->allowed && $this->grants->holds($area, $for, $target['entity'])) {
            return ['rule' => null, 'allowed' => $allowed];
        }
        $offered = array_find($this->offered($target, $standing, $proposal->id), fn (array $allow): bool => $allow[self::FOR] === $for);
        // Povolení nesmí ukončit dohodu, kterou karta neřekla.
        if ($offered === null || array_diff($offered[self::ENDS] ?? [], $told) !== []) {
            throw self::notOffered();
        }

        $grant = $this->grants->agreement($area, $for, $target['entity'], $proposal->id, $standing->heldBy) ?? throw self::notOffered();

        return ['rule' => $grant->rule, 'allowed' => $allowed];
    }

    /**
     * Povolení, která karta nabídne, každé s dohodami, které ukončí: jen ta, po kterých by její úkony prošly bez ptaní.
     *
     * @param  Target  $target
     * @return list<array{area: string, for: string, ends?: list<string>}>
     */
    private function offered(array $target, CardStanding $standing, string $proposalId): array
    {
        ['concern' => $concern, 'entity' => $entity, 'acts' => $acts] = $target;
        $area = self::areaOf($target, $standing);
        if ($area === null) {
            return [];
        }
        $crossed = $standing->because !== null;
        $candidates = match (true) {
            $crossed => $entity === null ? [] : [AreaGrants::CUSTOMER],
            default => $concern === null ? [] : $this->grants->offered($area, $entity, $concern->topic),
        };
        $offered = [];
        foreach ($candidates as $for) {
            $grant = $this->grants->agreement($area, $for, $entity, $proposalId, $standing->heldBy);
            if ($grant !== null && $this->grants->lets($grant, $acts)) {
                $offered[] = [self::AREA => $area, self::FOR => $for, ...($grant->ended === [] ? [] : [self::ENDS => $grant->ended])];
            }
        }

        return $offered;
    }

    /**
     * Oblast, kterou by volba povolila: úkonu, u kterého se dohody střetly, jinak ta, kterou říká karta. Karta bez vlastní
     * oblasti (šablona) má oblast svého jediného úkonu, ať jde poznat, že střet, který ukazovala, už není.
     *
     * @param  Target  $target
     */
    private static function areaOf(array $target, CardStanding $standing): ?string
    {
        return $standing->because !== null ? $standing->area : $target['concern']->area ?? (count($target['acts']) === 1 ? $target['acts'][0]->area : null);
    }

    /** @param  list<Act>  $acts */
    private static function standing(array $acts): CardStanding
    {
        return $acts === [] ? CardStanding::of([]) : ScopedMemo::remember(CardStanding::class.':'.hash('xxh128', serialize($acts)), fn (): CardStanding => CardStanding::of($acts));
    }

    /**
     * Úkony karty po odpovědi `$answer` ({@see CardConcern::acts()}); `null` i u karty, kterou druh nevyřídí nebo jejíž úkon
     * míří na něco, co ve firmě není: výpis kvůli ní nespadne. Čas odeslání úkony nemění, spočítají se jednou pro všechny.
     *
     * @param  array<string, mixed>  $answer
     * @return list<Act>|null
     */
    private static function acts(Proposal $proposal, array $answer): ?array
    {
        $answer = array_diff_key($answer, [SendTimeOffer::ANSWER => true]);

        return ScopedMemo::remember(self::class.":acts:{$proposal->id}:".json_encode($answer, JSON_THROW_ON_ERROR), function () use ($proposal, $answer): ?array {
            try {
                return CardConcern::acts($proposal, $answer);
            } catch (Rejection|ModelNotFoundException) {
                return null;
            }
        });
    }

    private static function notOffered(): Rejection
    {
        return new Rejection('allow_not_offered', 'Tohle povolení u téhle karty dát nejde, nic se nepotvrdilo. Potvrď kartu bez něj.');
    }

    /**
     * Co by „příště se neptat“ s odpovědí `$answer` povolilo a u koho; `null`, když karta volbu nemá. Karta, kterou druh
     * nevyřídí nebo jejíž úkon míří na něco, co ve firmě není, ji taky nemá: výpis kvůli ní nespadne.
     *
     * @param  array<string, mixed>  $answer
     * @return Target|null
     */
    private function target(Proposal $proposal, array $answer, ?string $ofCard): ?array
    {
        if ($proposal->requires_signature) {
            return null;
        }
        try {
            $concern = CardConcern::of($proposal, $answer);
            $acts = self::acts($proposal, $answer);
            $customers = $acts === null || ($concern === null && $acts === []) ? [] : ($concern?->customers($ofCard) ?? [$ofCard]);
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }
        if ($acts === null || count($customers) !== 1 || ! self::onCard($customers[0], $ofCard)) {
            return null;
        }

        [$customer] = $customers;
        // Sloučený člověk na výsledného; ve výpisu jednou pro všechny jeho karty jako dohody ({@see extend()}).
        $entity = $customer === null ? null : ScopedMemo::remember(self::class.":person:{$customer}", fn (): EntityRef => Person::ref(PersonMerge::currentId($customer)));

        return ['concern' => $concern, 'entity' => $entity, 'acts' => $acts];
    }

    /** Míří úkon na zákazníka karty (i sloučeného), nebo karta u žádného zákazníka nečeká (rozhovor s Bárou)? */
    private static function onCard(?string $customer, ?string $ofCard): bool
    {
        return $customer === $ofCard || ($customer !== null && ($ofCard === null || PersonMerge::currentId($customer) === PersonMerge::currentId($ofCard)));
    }
}
