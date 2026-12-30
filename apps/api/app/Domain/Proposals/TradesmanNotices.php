<?php

namespace App\Domain\Proposals;

use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Types\Notice\NoticeType;
use Closure;

/**
 * Zpráva řemeslníkovi, která jen informuje (oznámení), jedna na klíč: kdo ji zakládá z jiné domény, jde přes tenhle
 * port a druh návrhu nezná. Opakované volání se stejným klíčem druhou zprávu nezaloží.
 */
interface TradesmanNotices
{
    /**
     * Položí zprávu nad subjektem `$subjectType`/`$subjectId` pod klíčem `$key`, pokud tam ještě není. Text
     * dodá `$text` až potom; `null` = zpráva nevznikne. S `$quiet` je jen v aplikaci, na telefon nepřijde.
     *
     * @param  Closure(): ?string  $text
     * @param  list<string>  $people  lidé, o kterých text je a z předmětu neplynou ({@see NoticeType::PEOPLE})
     */
    public function raise(string $companyId, string $subjectType, string $subjectId, string $key, Closure $text, bool $quiet = false, array $people = []): void;

    /**
     * Zpráva k věci, která patří zakázce, nebo jen člověku: u zakázky, bez ní v jeho místnosti (#1885). Vrátí ji
     * nezaloženou; `null`, když věc nemá zakázku a člověk místnost, pak ji není kam dát.
     */
    public function forJobOrRoom(?string $jobId, ?string $roomId, string $text, string $key): ?RaiseProposal;
}
