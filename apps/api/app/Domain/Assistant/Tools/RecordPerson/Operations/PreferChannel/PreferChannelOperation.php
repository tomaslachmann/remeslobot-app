<?php

namespace App\Domain\Assistant\Tools\RecordPerson\Operations\PreferChannel;

use App\Domain\Actions\Actions;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\RecordPerson\Operations\PersonOperation;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\People\Actions\SetPreferredChannel;
use App\Domain\People\Person;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Support\Tenancy\CompanyContext;

/**
 * Operace `prefer_channel` (#1996, zakladatel 13. 12. 2026: přání kanálu „Zapíše rovnou“): řemeslník řekne, kudy chce
 * člověk zprávy dostávat („Nováková chce faktury e-mailem“), a Bára to zapíše rovnou ({@see SetPreferredChannel}); nové
 * přání přepíše staré. Podle přání pak jdou doklady, nabídky a zprávy, které zahajujeme, když tím kanálem jde psát
 * (`ReachableChannels::preferred`). Výsledek řekne, jestli tím kanálem jde psát už teď.
 */
final readonly class PreferChannelOperation implements PersonOperation
{
    public const string NAME = 'prefer_channel';

    /** Bez člověka nebo kanálu. TODO(#746): změna textu pro model bez evalu. */
    public const string INCOMPLETE = 'Nic se nezapsalo: pošli person_id člověka (z hledání, ze záznamu nebo z kandidátů) a preferred_channel, kanál, kterým chce zprávy dostávat.';

    /** `%1$s` kdo, `%2$s` slova kanálu („e-mailem“). TODO(#746): změna textu pro model bez evalu. */
    public const string SAVED = 'Zapsáno: %1$s chce doklady, nabídky a zprávy, které mu firma posílá sama, dostávat %2$s.';

    /** Za {@see self::SAVED}, když tím kanálem teď psát nejde. TODO(#746): změna textu pro model bez evalu. */
    public const string LATER = ' Tím kanálem mu ale teď psát nejde (chybí na to kontakt, nebo tudy zprávy zatím neodcházejí), takže do té doby půjdou jako dosud; řekni to řemeslníkovi.';

    private const string REJECTED = 'Nic se nezapsalo: %s Zeptej se řemeslníka, kudy mu psát.';

    public function __construct(private Actions $actions, private Channels $channels) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** TODO(#746): změna textu pro model bez evalu. */
    public function description(): string
    {
        return self::NAME.': zapíše existujícímu (person_id), kudy chce dostávat doklady, nabídky a zprávy od firmy (preferred_channel); nové přání nahradí staré. '
            .'Po zápisu řemeslníkovi jednou větou řekni, co jsi zapsala';
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $channel = $call->input[RecordPersonTool::CHANNEL_FIELD] ?? null;
        if (! is_string($channel) || $channel === '' || ! array_key_exists('person_id', $call->input)) {
            return ToolOutcome::error(self::INCOMPLETE);
        }
        $person = CompanyContext::run($run->turn->companyId, fn (): ?Person => PersonTargets::byId($call));
        if ($person === null) {
            return PersonTargets::unresolved(RecordPersonTool::NAME, [], '', $call, SearchRecordsTool::NAME);
        }
        $result = $this->actions->run($run->actor(), new SetPreferredChannel($person->id, $channel), RecordPersonTool::key($run, [self::NAME, $person->id, $channel]));
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, sprintf(self::REJECTED, (string) $result->reason));
        }
        $now = CompanyContext::run($run->turn->companyId, fn (): ?string => app(PersonContact::class)->offer($person->id)->replyChannel) === $channel;

        return ToolOutcome::fromAction($result, sprintf(self::SAVED, RecordPersonTool::described($run, $person->id), $this->channels->get($channel)->viaWords()).($now ? '' : self::LATER));
    }
}
