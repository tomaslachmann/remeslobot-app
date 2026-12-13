<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\ReachableChannels;

/**
 * Přání kanálu (#1996, zakladatel 13. 12. 2026: „Zapíše rovnou (Doporučeno)“, rozsah „Vše, co zahajujeme“): člověk
 * chce dostávat doklady, nabídky a zprávy, které mu zahajujeme, kanálem `$channel`. Nové přání přepíše staré. Že si
 * o kanál řekl, pozná model, kód jen ověří jméno proti registru kanálů: kanál, kterým se jen mluví (hovor), psaným
 * přáním být nemůže (`unknown_channel`). Kanál, kterým mu zatím psát nejde (chybí kontakt, kanál ještě neodesílá), se
 * uloží také; použije se, až jím psát půjde ({@see ReachableChannels::preferred()}).
 *
 * Třída rizika je volná, stejně jako zákaz kontaktu: je to přání člověka o něm samém, nic ven nepošle a kanál vybírá
 * jen mezi jeho zapsanými kontakty. Stejné přání znovu nic nezapíše (`changed` je `false`). Rozsah zákazníka stropu
 * (`ConcernsCustomer`) akce nedeklaruje, stejně jako zápis kontaktu řemeslníkem (`AddPersonIdentifier`): volá ji i
 * `record_person`, jehož brána zákazníka nemá, a pod stropem projde jen jako volná. Člověka v tahu zákazníka dává tah
 * (zákazník místnosti), nikdy argument modelu.
 */
final readonly class SetPreferredChannel implements Action, Free
{
    public const string UNKNOWN = 'unknown_channel';

    public function __construct(public string $personId, public string $channel) {}

    /**
     * @throws Rejection neznámý nebo mluvený kanál (`unknown_channel`), sloučený člověk (`person_merged`)
     */
    public function handle(ActionContext $context): array
    {
        $channel = app(Channels::class)->find($this->channel);
        if ($channel === null || $channel->spokenReplies()) {
            throw new Rejection(self::UNKNOWN, 'Takovým kanálem psát nejde.', ['channel' => $this->channel]);
        }
        $person = UnmergedPerson::lock($this->personId);
        $changed = $person->preferred_channel !== $channel->name();

        if ($changed) {
            $person->preferred_channel = $channel->name();
            AggregateVersion::advance($person, $person->version);
            $person->save();
        }

        return ['person_id' => $person->id, 'preferred_channel' => $person->preferred_channel, 'changed' => $changed, 'version' => $person->version];
    }
}
