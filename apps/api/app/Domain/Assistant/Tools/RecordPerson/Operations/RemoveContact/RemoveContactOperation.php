<?php

namespace App\Domain\Assistant\Tools\RecordPerson\Operations\RemoveContact;

use App\Domain\Actions\Actions;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\RecordPerson\Operations\PersonOperation;
use App\Domain\Assistant\Tools\RecordPerson\Operations\Record\RecordOperation;
use App\Domain\Assistant\Tools\RecordPerson\RecordPersonTool;
use App\Domain\Assistant\Tools\SaveCustomerContact\SaveCustomerContactTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\People\Actions\RemovePersonIdentifier;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;

/**
 * Operace `remove_contact` (#1566): řemeslník větou odebere člověku špatný nebo starý telefon či e-mail
 * ({@see RemovePersonIdentifier}, jeden kontakt na volání). Oprava („to číslo je špatně, má 777 000 111“) jsou dvě
 * volání: napřed {@see RecordOperation} s novým kontaktem, pak odebrání starého; v tomto pořadí člověk nezůstane bez
 * kontaktu a čekající zpráva odebrání nezastaví. Kontakt, který člověk nemá, nic nezmění; poslední kontakt odebrat jde
 * a model dostane, že mu teď nejde psát. Telefon a e-mail ověří kód (`IdentifierTypes`).
 */
final readonly class RemoveContactOperation implements PersonOperation
{
    public const string NAME = 'remove_contact';

    /** Bez člověka nebo s jiným počtem kontaktů než jeden. TODO(#746): změna textu pro model bez evalu. */
    public const string ONE_CONTACT = 'Nic se neodebralo: pošli person_id člověka (z hledání, ze záznamu nebo z kandidátů) a právě jeden kontakt, phone nebo email, který se má odebrat. Druhý odeber dalším voláním.';

    /** Kontakt, který člověk nemá; `%s` je kdo. TODO(#746): změna textu pro model bez evalu. */
    public const string NOT_HIS = 'Nic se neodebralo: %s takový kontakt nemá. Řekni řemeslníkovi, jaké kontakty u něj máš, a zeptej se, který myslel.';

    /** `%s` je kdo, po odebrání se zbylými kontakty. TODO(#746): změna textu pro model bez evalu. */
    public const string REMOVED = 'Odebráno: %s ten kontakt už nemá.';

    /** Za {@see self::REMOVED}, když člověku nezbyl žádný kontakt. TODO(#746): změna textu pro model bez evalu. */
    public const string NONE_LEFT = ' Jiný telefon ani e-mail teď nemá, takže mu nejde psát; řekni to řemeslníkovi.';

    /** Na kontakt čeká odchozí zpráva. TODO(#746): změna textu pro model bez evalu. */
    public const string AWAITED = 'Nic se neodebralo: na ten kontakt čeká odchozí zpráva a jiný kontakt toho druhu člověk nemá. '
        .'Je-li to oprava, zapiš napřed nový kontakt (operation '.RecordOperation::NAME.') a pak starý odeber znovu; jinak řekni řemeslníkovi, že ho teď odebrat nejde.';

    private const string REJECTED = 'Nic se neodebralo: %s Zeptej se řemeslníka, jak to má být správně.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** TODO(#746): změna textu pro model bez evalu. */
    public function description(): string
    {
        return self::NAME.': odebere existujícímu (person_id) jeden špatný nebo starý kontakt, phone nebo email, jak ho má zapsaný. '
            .'Opravu („to číslo je špatně, má …“) uděláš dvěma voláními: napřed '.RecordOperation::NAME.' s novým kontaktem, pak '.self::NAME.' se starým, ale až když zápis nového prošel (skončil-li chybou, třeba že číslo patří jinému člověku, staré neodebírej, ať člověk nezůstane bez kontaktu); '
            .'po odebrání řemeslníkovi jednou větou řekni, co jsi odebrala a co přidala';
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $contacts = SaveCustomerContactTool::contacts($call);
        if (count($contacts) !== 1 || ! array_key_exists('person_id', $call->input)) {
            return ToolOutcome::error(self::ONE_CONTACT);
        }
        $person = CompanyContext::run($run->turn->companyId, fn (): ?Person => PersonTargets::byId($call));
        if ($person === null) {
            return PersonTargets::unresolved(RecordPersonTool::NAME, [], '', $call, SearchRecordsTool::NAME);
        }
        $type = array_key_first($contacts);
        $action = new RemovePersonIdentifier($person->id, $type, $contacts[$type]);
        $result = $this->actions->run($run->actor(), $action, RecordPersonTool::key($run, [self::NAME, $person->id, $contacts]));
        if (! $result->ok()) {
            $text = $result->rejectionCode('') === RemovePersonIdentifier::AWAITED ? self::AWAITED : sprintf(self::REJECTED, (string) $result->reason);

            return ToolOutcome::fromAction($result, $text);
        }
        $described = RecordPersonTool::described($run, $person->id);
        if (($result->data['removed'] ?? false) !== true) {
            return ToolOutcome::fromAction($result, sprintf(self::NOT_HIS, $described));
        }
        $anyLeft = CompanyContext::run($run->turn->companyId, fn (): bool => $person->identifiers()->exists());

        return ToolOutcome::fromAction($result, sprintf(self::REMOVED, $described).($anyLeft ? '' : self::NONE_LEFT));
    }
}
