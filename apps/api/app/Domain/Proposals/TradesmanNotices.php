<?php

namespace App\Domain\Proposals;

use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use Closure;

/**
 * Zpráva řemeslníkovi, která jen informuje (oznámení), jedna na klíč: kdo ji zakládá z jiné domény, jde přes tenhle
 * port a druh návrhu nezná. Opakované volání se stejným klíčem druhou zprávu nezaloží.
 */
interface TradesmanNotices
{
    /**
     * Položí zprávu nad subjektem `$subjectType`/`$subjectId` pod klíčem `$key`, pokud tam ještě není. Text
     * dodá `$text` až potom; `null` = zpráva nevznikne. `$about` říká, o čem je; jak se o ní řemeslník dozví, rozhodnou dohody.
     *
     * @param  Closure(): ?string  $text
     * @param  list<string>  $people  lidé, o kterých text je a z předmětu neplynou: model podle nich ví, o koho jde, a najde ho výmaz
     */
    public function raise(string $companyId, string $subjectType, string $subjectId, string $key, About $about, Closure $text, array $people = []): void;

    /**
     * Zpráva k věci, která patří zakázce, nebo jen člověku: u zakázky, bez ní v jeho místnosti (#1885). Vrátí ji
     * nezaloženou; `null`, když věc nemá zakázku a člověk místnost, pak ji není kam dát.
     */
    public function forJobOrRoom(?string $jobId, ?string $roomId, string $text, string $key, About $about): ?RaiseProposal;
}
