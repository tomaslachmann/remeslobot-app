<?php

namespace App\Domain\Proposals\Types\Question;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\Named;

/**
 * Obsah otázky (druh návrhu `question`): modul v podsložce `Contents/<Obsah>` registrovaný pod
 * {@see ProposalsServiceProvider::QUESTION_CONTENTS}. Jméno modulu je diskriminátor `kind`
 * v obsahu návrhu (`{"kind": "text", …}`), podle kterého obsah pozná i aplikace. Druh otázky
 * se podle obsahu nevětví: ověření a nabídnuté možnosti říká modul.
 */
interface QuestionContent extends Named
{
    /**
     * Ověří obsah návrhu včetně `kind`; pole navíc jsou chyba.
     *
     * @param  array<string, mixed>  $payload
     *
     * @throws Rejection
     */
    public function validate(array $payload, string $code): void;

    /**
     * Možnosti, ze kterých řemeslník smí vybrat odpovědí `{"option": …}`; prázdné = jen vlastní slova.
     *
     * @param  array<string, mixed>  $payload  ověřený obsah
     * @return list<string>
     */
    public function options(array $payload): array;
}
