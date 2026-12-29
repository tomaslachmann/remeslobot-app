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
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\AreaGrants;
use App\Support\Memo\ScopedMemo;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * „Příště se neptat“ přímo na kartě (#488; zakladatel 5. 11. 2026: „mít takový to potvrzovaci tlačítko s dropdownem napravo,
 * kde bude přístě se neptat“). Souhlas nabídne ještě jednou s polem {@see Answer::ALLOW}
 * (`{"decision": "approve", "allow": {"area": "appointments", "for": "customer"}}`): řemeslník tím kartu potvrdí a zároveň
 * povolí celou oblast u jejího zákazníka (`customer`), nebo u všech (`everyone`).
 *
 * Volbu má jen odpověď, po které karta provede příkaz s oblastí. Oblast a zákazníka říká {@see CardConcern}: povolení
 * dostane zákazník, na kterého míří úkon, ne místnost karty. Volbu nemá karta, jejíž úkony míří na víc zákazníků nebo na
 * jiného, než u kterého čeká, ani otázka, na kterou se Bára ptá i s dohodou (srážka). Pro koho
 * povolit jde, říkají dohody ({@see AreaGrants}). Karta, která chce podpis zařízení, volbu nemá nikdy (zakladatel
 * 5. 11. 2026: „Peníze jen v nastavení (Recommended)“). Ukončí-li povolení jinou dohodu („zeptej se“ o potvrzení přijetí),
 * volba nese její větu a karta ji řekne; bez ní se povolení nezapíše. Volby jsou jen ve výpisu pro aplikaci, Bára je nevidí a za uživatele je poslat nemůže.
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
            foreach (ScopedMemo::remember(self::class.":{$target['area']}:{$target['entity']?->id}:{$target['topic']}", fn (): array => $this->offered($target)) as $allow) {
                $allowing[] = [...$choice, Answer::ALLOW => $allow];
            }
        }

        return new AnswerOptions([...$options->choices, ...$allowing], $options->freeTextField, $options->morningAt);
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
        if ($target === null || $target['area'] !== $area) {
            throw self::notOffered();
        }
        $this->grants->lock($context, $for, $target['entity']);
        $allowed = [self::AREA => $area, self::FOR => $for];
        if ($this->grants->holds($area, $for, $target['entity'])) {
            return ['rule' => null, 'allowed' => $allowed];
        }
        // Povolení nesmí ukončit dohodu, kterou karta neřekla.
        if (! in_array($for, $this->grants->offered(...$target), true) || array_diff($this->grants->ends($area, $for, $target['entity']), $told) !== []) {
            throw self::notOffered();
        }

        return ['rule' => $this->grants->agreement($area, $for, $target['entity'], $proposal->id), 'allowed' => $allowed];
    }

    /**
     * Povolení, která karta nabídne, každé s dohodami, které ukončí.
     *
     * @param  array{area: string, entity: EntityRef|null, topic: string|null}  $target
     * @return list<array{area: string, for: string, ends?: list<string>}>
     */
    private function offered(array $target): array
    {
        return array_map(function (string $for) use ($target): array {
            $ends = $this->grants->ends($target['area'], $for, $target['entity']);

            return [self::AREA => $target['area'], self::FOR => $for, ...($ends === [] ? [] : [self::ENDS => $ends])];
        }, $this->grants->offered(...$target));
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
     * @return array{area: string, entity: EntityRef|null, topic: string|null}|null
     */
    private function target(Proposal $proposal, array $answer, ?string $ofCard): ?array
    {
        if ($proposal->requires_signature) {
            return null;
        }
        try {
            $concern = CardConcern::of($proposal, $answer);
            $customers = $concern?->customers($ofCard) ?? [];
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }
        if ($concern === null || count($customers) !== 1 || ! self::onCard($customers[0], $ofCard)) {
            return null;
        }

        [$customer] = $customers;
        // Sloučený člověk na výsledného; ve výpisu jednou pro všechny jeho karty jako dohody ({@see extend()}).
        $entity = $customer === null ? null : ScopedMemo::remember(self::class.":person:{$customer}", fn (): EntityRef => Person::ref(PersonMerge::currentId($customer)));

        return ['area' => $concern->area, 'entity' => $entity, 'topic' => $concern->topic];
    }

    /** Míří úkon na zákazníka karty (i sloučeného), nebo karta u žádného zákazníka nečeká (rozhovor s Bárou)? */
    private static function onCard(?string $customer, ?string $ofCard): bool
    {
        return $customer === $ofCard || ($customer !== null && ($ofCard === null || PersonMerge::currentId($customer) === PersonMerge::currentId($ofCard)));
    }
}
