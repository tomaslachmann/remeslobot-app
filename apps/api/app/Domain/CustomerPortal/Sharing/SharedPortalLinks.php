<?php

namespace App\Domain\CustomerPortal\Sharing;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\CustomerPortal\CustomerPortalServiceProvider;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\CustomerPortal\PortalLinks;
use App\Support\Database\Transaction;
use Illuminate\Container\Attributes\Tag;
use LogicException;

/**
 * Odkaz do portálu, který řemeslník pošle zákazníkovi sám (#2047; zakladatel 15. 12. 2026: „Tlačítko Sdílet v mobilu
 * (Doporučeno)“), když ho Bára poslat nemůže. Vydává ho týž mechanismus a pro téhož příjemce jako zpráva s odkazem
 * ({@see PortalMessages}, {@see PortalLinks::issueLinked()}): odkaz zakázky záznamu, u dokladu bez zakázky odkaz na
 * jeho člověka, s platností odkazu do portálu ({@see PortalLinks}). Nic silnějšího, než co zákazníkovi odchází zprávou.
 * Který druh záznamu ID patří, řeknou moduly {@see SharedRecord}; podle druhu se tu nevětví.
 */
final readonly class SharedPortalLinks
{
    public const string EXPIRED = 'portal_link_expired';

    /** @param  iterable<SharedRecord>  $records  druhy záznamů ({@see CustomerPortalServiceProvider::SHARED_RECORDS}) */
    public function __construct(private PortalLinks $links, #[Tag(CustomerPortalServiceProvider::SHARED_RECORDS)] private iterable $records) {}

    /**
     * Vydá odkaz do portálu k záznamu `$recordId` firmy aktéra `$actor` pod klíčem `$idempotencyKey` a vrátí jeho adresu,
     * nebo `null`, když záznam ve firmě není nebo ho stránka portálu neukazuje. Opakování pod týmž klíčem vrátí týž
     * odkaz. Zákazníkovi nic neposílá, místnost ani kontakt nepotřebuje. Běží ve firmě aktéra.
     *
     * @throws Rejection vydání odmítla akce, nebo by odkaz zákazníkovi už nic neukázal (zakázka dávno skončila)
     */
    public function issue(Actor $actor, string $recordId, string $idempotencyKey): ?string
    {
        $companyId = $actor->companyId ?? throw new LogicException('Odkaz do portálu vydává uživatel firmy.');
        foreach ($this->records as $record) {
            $recipient = $record->recipient($recordId);
            if ($recipient !== null) {
                // Uložený bod: mrtvý odkaz se vrátí i se záznamem příkazu, nezůstane po něm nic.
                return Transaction::run(function () use ($actor, $companyId, $recipient, $idempotencyKey): string {
                    $linkId = $this->links->issueLinked($actor, $recipient->jobId, $recipient->personId, $idempotencyKey);

                    return $this->links->url($companyId, $linkId) ?? throw new Rejection(self::EXPIRED, 'Odkaz do portálu by zákazníkovi už nic neukázal: zakázka skončila před víc než '.PortalLinks::VALID_DAYS_AFTER_JOB_END.' dny.');
                });
            }
        }

        return null;
    }
}
