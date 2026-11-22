<?php

namespace App\Domain\Proposals\Types\Question\Contents\Collision;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Support\Time\IsoTimeRange;

/**
 * Společný základ otázek srážky (rozhodnutí zakladatele 3 v #27): podržení čeká na řemeslníka
 * a kryje se s dřívějším čekajícím termínem pracovníka. Návrh řešení je, že čas dostane dřívější
 * termín (`kept_appointment_id`) a pozdějšímu (`appointment_id`) parťák nabídne `alternatives`.
 *
 * `{"kind": …, "appointment_id": …, "version": …, "kept_appointment_id": …, "kept_version": …,
 * "alternatives": [{"starts_at": …, "ends_at": …}, …]}`; verze termínů v době otázky, aby stará
 * odpověď nezměnila novější čas; `alternatives` jsou nejvýš 2 volné časy z kalendáře (ISO 8601).
 * Větu složí aplikace. `accept` provede návrh řešení ({@see self::accepted()}), `decline` nic:
 * srážku pak řemeslník rozhodne sám. Jak návrh přijmout, říká modul podle toho, na koho dřívější
 * termín čeká.
 *
 * TODO(#352): od části 4a tuhle otázku nic nezakládá, srážku řeší návrh z myšlení (`collision_resolution`). Druhy
 * zůstávají v registru jen do části 4b, která je smaže i s kontraktem a mobilem.
 */
abstract readonly class CollisionQuestion extends QuestionContentModule
{
    private const string ACCEPT = 'accept';

    private const string DECLINE = 'decline';

    /**
     * Příkaz, kterým řemeslník návrh řešení přijme.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     */
    abstract protected function accepted(array $payload): CommandCall;

    protected function shape(): array
    {
        return PayloadSchema::object([
            'kind' => PayloadSchema::names($this->name()),
            'appointment_id' => PayloadSchema::ID,
            'version' => PayloadSchema::COUNT,
            'kept_appointment_id' => PayloadSchema::ID,
            'kept_version' => PayloadSchema::COUNT,
            'alternatives' => PayloadSchema::listOf(self::alternative()),
        ]);
    }

    /**
     * Jiný čas v seznamu `alternatives`.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private static function alternative(): array
    {
        return PayloadSchema::object(['starts_at' => PayloadSchema::DATE_TIME, 'ends_at' => PayloadSchema::DATE_TIME]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
        PayloadFields::id($payload, 'appointment_id', $code);
        PayloadFields::count($payload, 'version', $code);
        PayloadFields::id($payload, 'kept_appointment_id', $code);
        PayloadFields::count($payload, 'kept_version', $code);
        $alternatives = $payload['alternatives'];

        if (! is_array($alternatives) || ! array_is_list($alternatives) || count($alternatives) > 2) {
            throw new Rejection($code, 'Návrh řešení má nejvýš dva jiné časy.');
        }
        foreach ($alternatives as $alternative) {
            /** @var array<string, mixed> $slot */
            $slot = is_array($alternative) ? $alternative : [];
            PayloadSchema::only($slot, self::alternative(), $code);
            if (IsoTimeRange::fromFields($slot) === null) {
                throw new Rejection($code, 'Jiný čas musí být v ISO 8601 s posunem a mít kladnou délku.');
            }
        }
    }

    public function options(array $payload): array
    {
        return [self::ACCEPT, self::DECLINE];
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        return ($answer['option'] ?? null) === self::ACCEPT ? $this->accepted($payload) : null;
    }

    /**
     * Oba termíny srážky: pozdější a dřívější, kterému návrh řešení čas nechává (u srážky s nabídkou
     * je to i `winner_appointment_id` příkazu).
     */
    public function appointmentIds(array $payload): array
    {
        return [(string) PayloadFields::id($payload, 'appointment_id', 'invalid_payload'), (string) PayloadFields::id($payload, 'kept_appointment_id', 'invalid_payload')];
    }

    /** Karta rozhoduje o termínu: k témuž tématu druhá otázka nevznikne (#1181). */
    public function decisionTopic(array $payload): string
    {
        return DecisionTopic::WORK_DATE;
    }

    /** Otázku srážky zakládal konzument logu z události termínu, mimo tah. */
    public function raisedOutsideTurn(): bool
    {
        return true;
    }

    /**
     * Otázka srážky nese, kdo co chtěl a proč to parťák nedokončil (srážka s návrhem řešení):
     * předání tahu nahrazuje, řemeslník dostane jedinou otázku (rozhodnutí k PR #401, srážka
     * termínu v tahu zákazníka). Zakládá ji konzument logu mimo tah; tah se o ní dozví z výsledku
     * nástroje podržení (`ToolOutcome::$pendingQuestion`).
     */
    public function replacesHandoff(): bool
    {
        return true;
    }
}
