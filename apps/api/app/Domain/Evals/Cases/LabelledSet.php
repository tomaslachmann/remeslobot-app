<?php

namespace App\Domain\Evals\Cases;

use InvalidArgumentException;

/**
 * Případy z ručně označené sady místo ze složky YAML (`evals:run --labelled-set=…`, běh B #568).
 * Jádro zná jen tohle rozhraní, implementaci registruje `EvalsServiceProvider`.
 *
 * TODO(#569): po přepnutí na promptfoo se smaže i s volbou.
 */
interface LabelledSet
{
    /**
     * Sada se ověří celá dřív, než se zavolá model.
     *
     * @return list<EvalCase>
     *
     * @throws InvalidArgumentException když sada nejde přečíst nebo je vadná
     */
    public function load(string $path): array;
}
