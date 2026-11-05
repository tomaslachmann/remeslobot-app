<?php

namespace App\Domain\Evals\Kinds\ChangeSentence;

use Closure;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * Varianta modelu věty pro běh případu `change_sentence`: nastaví to, co v aplikaci nastavuje
 * konfigurace (`ai.change_sentence`), takže věta jde stejnou cestou jako v aplikaci.
 */
final readonly class SentenceVariant
{
    private const string CONFIGURED = 'config';

    public function __construct(
        public string $name,
        public ?string $model,
        public ?string $thinking,
        public ?string $effort,
    ) {}

    /** Varianta z konfigurace aplikace: běžný případ eval sady. */
    public static function configured(): self
    {
        /** @var array{model: ?string, thinking: ?string, effort: ?string} $settings */
        $settings = Config::array('ai.change_sentence');

        return new self(self::CONFIGURED, $settings['model'], $settings['thinking'], $settings['effort']);
    }

    /**
     * Varianty srovnání z `ai.evals.change_sentence_variants`, jen vybrané, když je výběr
     * v `ai.evals.change_sentence_only` (`EVAL_SENTENCE_VARIANTS`): překlep v placeném běhu odmítne.
     *
     * @return list<self>
     */
    public static function compared(): array
    {
        /** @var list<array{name: string, model: string, thinking: string, effort: string}> $variants */
        $variants = Config::array('ai.evals.change_sentence_variants');

        /** @var list<string> $only */
        $only = Config::array('ai.evals.change_sentence_only');
        $unknown = array_diff($only, array_column($variants, 'name'));
        if ($unknown !== []) {
            throw new InvalidArgumentException('Neznámá varianta věty: '.implode(', ', $unknown).'.');
        }
        $chosen = $only === [] ? $variants : array_filter($variants, fn (array $variant) => in_array($variant['name'], $only, true));

        return array_values(array_map(fn (array $variant) => new self($variant['name'], $variant['model'], $variant['thinking'], $variant['effort']), $chosen));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $run
     * @return T
     */
    public function during(Closure $run): mixed
    {
        $original = Config::get('ai.change_sentence');
        Config::set('ai.change_sentence.model', $this->model);
        Config::set('ai.change_sentence.thinking', $this->thinking);
        Config::set('ai.change_sentence.effort', $this->effort);

        try {
            return $run();
        } finally {
            Config::set('ai.change_sentence', $original);
        }
    }
}
