<?php

namespace App\Domain\Proposals\Allowances;

use App\Domain\Actions\Action;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Commands\OffersAutonomy;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\AreaGrants;
use App\Support\Memo\ScopedMemo;

/**
 * „Příště se neptat“ přímo na kartě (#488; zakladatel 5. 11. 2026: „mít takový to potvrzovaci tlačítko s dropdownem napravo,
 * kde bude přístě se neptat“). Souhlas nabídne ještě jednou s polem {@see Answer::ALLOW}
 * (`{"decision": "approve", "allow": {"area": "appointments", "for": "customer"}}`): řemeslník tím kartu potvrdí a zároveň
 * povolí celou oblast u jejího zákazníka (`customer`), nebo u všech (`everyone`).
 *
 * Volbu má jen odpověď, po které karta provede příkaz s oblastí: říká ji příkaz sám ({@see OffersAutonomy}), nebo akce,
 * o kterých rozhoduje dohoda ({@see GrantedByAgreement}); jádro se podle druhu nevětví. Pro koho povolit jde, říkají dohody
 * ({@see AreaGrants}). Karta, která chce podpis zařízení, volbu nemá nikdy (zakladatel 5. 11. 2026: „Peníze jen v nastavení
 * (Recommended)“). Volby jsou jen ve výpisu pro aplikaci, Bára je nevidí a za uživatele je poslat nemůže.
 */
final readonly class CardAllowances
{
    private const string AREA = 'area';

    private const string FOR = 'for';

    public function __construct(private ProposalTypes $types, private DeferredCommands $commands, private ActionAreas $areas, private AreaGrants $grants, private ProposalSubjects $subjects) {}

    /**
     * Odpovědi karty `$proposal` zákazníka `$personId` rozšířené o volby s povolením, za ostatními. Dohody téhož zákazníka
     * se v jednom běhu {@see ScopedMemo} čtou jednou pro všechny jeho karty. Karta, kterou druh nevyřídí, volbu nemá.
     */
    public function extend(Proposal $proposal, AnswerOptions $options, ?string $personId): AnswerOptions
    {
        $allowing = [];
        foreach ($options->choices as $choice) {
            try {
                $autonomy = $this->autonomy($proposal, $choice);
            } catch (Rejection) {
                $autonomy = null;
            }
            if ($autonomy === null) {
                continue;
            }
            $key = self::class.':'.implode(':', [$autonomy['area'], $autonomy['topic'], $personId]);
            foreach (ScopedMemo::remember($key, fn (): array => $this->grants->offered($autonomy['area'], $personId, $autonomy['topic'])) as $for) {
                $allowing[] = [...$choice, Answer::ALLOW => [self::AREA => $autonomy['area'], self::FOR => $for]];
            }
        }

        return new AnswerOptions([...$options->choices, ...$allowing], $options->freeTextField, $options->morningAt);
    }

    /**
     * Dohoda, kterou přijatá odpověď `$answer` s volbou `$allow` povoluje, spočítaná znovu podle dnešního stavu. Volba nese
     * i oblast, kterou řemeslník na kartě viděl: jiná se nezapíše.
     *
     * @param  array<string, mixed>  $answer  přijatá odpověď bez volby
     * @param  array<string, mixed>  $allow  volba, jak přišla
     * @return array{rule: AgreeRule, allowed: array{area: string, for: string}}
     *
     * @throws Rejection `invalid_answer`, `allow_not_offered`
     */
    public function chosen(Proposal $proposal, array $answer, array $allow): array
    {
        PayloadFields::only($allow, [self::AREA, self::FOR], [], 'invalid_answer');
        $area = PayloadFields::text($allow, self::AREA, 'invalid_answer');
        $for = PayloadFields::oneOf($allow, self::FOR, [AreaGrants::CUSTOMER, AreaGrants::EVERYONE], 'invalid_answer');
        $autonomy = $this->autonomy($proposal, $answer);
        $personId = $this->subjects->get($proposal->subject_type)->customerId($proposal->subject_id);
        if ($autonomy === null || $autonomy['area'] !== $area || ! in_array($for, $this->grants->offered($area, $personId, $autonomy['topic']), true)) {
            throw new Rejection('allow_not_offered', 'Tohle povolení u téhle karty dát nejde, nic se nepotvrdilo. Potvrď kartu bez něj.');
        }

        return ['rule' => $this->grants->agreement($area, $for, $personId, $proposal->id), 'allowed' => [self::AREA => $area, self::FOR => $for]];
    }

    /**
     * Oblast, ve které by se Bára s dohodou příště neptala, kdyby karta dostala odpověď `$answer`; `null`, když po ní karta
     * příkaz s jedinou oblastí neprovede. Vyřízení se jen spočítá na kopii karty.
     *
     * @param  array<string, mixed>  $answer
     * @return array{area: string, topic: string|null}|null
     *
     * @throws Rejection
     */
    private function autonomy(Proposal $proposal, array $answer): ?array
    {
        if ($proposal->requires_signature) {
            return null;
        }
        $probe = clone $proposal;
        $probe->answer = $answer;
        $call = $this->types->get($proposal->type)->settle($probe)->command;
        $command = $call === null ? null : $this->commands->find($call->name);
        if ($command instanceof OffersAutonomy) {
            return $command->offeredAutonomy($call->input);
        }
        if (! $command instanceof GrantedByAgreement) {
            return null;
        }
        $areas = array_unique(array_map(fn (Action $action): ?string => $this->areas->of($action::class)?->name(), $command->grantedActions($call->input)));
        $area = count($areas) === 1 ? reset($areas) : null;

        return $area === null ? null : ['area' => $area, 'topic' => null];
    }
}
