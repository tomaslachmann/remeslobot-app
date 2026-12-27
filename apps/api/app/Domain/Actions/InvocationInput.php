<?php

namespace App\Domain\Actions;

use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Internal\InvocationLog;
use App\Domain\Actions\Internal\MissingAggregate;
use App\Domain\Actions\Internal\Owner;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\People\PersonCustomer;
use App\Support\Database\Jsonb;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use stdClass;

/**
 * Vstup záznamu příkazu, který se má skutečně zapomenout (#284, zakladatel 9. 11. 2026: „Paměť
 * a vstup příkazu“): záznam příkazu drží veřejné vlastnosti akce, tedy i text, který akce
 * zapsala. Jediné místo, kudy ho smí vyprázdnit jiný modul; do tabulky záznamů sám nesahá.
 * Jde to jen u akcí se značkou {@see ForgettableInput}.
 *
 * Vyprázdní se vstup záznamu a všech odmítnutých pokusů téhož typu u téhož vlastníka, tedy
 * i dřívějších odmítnutých pokusů se stejným idempotenčním klíčem (jiný pokus než jeden platný
 * a odmítnuté klíč mít nemůže): odmítnutý pokus nic neprovedl, takže z něj nejde poznat, čí
 * text nese, a auditní stopa se neztratí (záznam, výsledek i důvod zůstávají). Opakování
 * původního příkazu se stejným klíčem pak skončí `IdempotencyKeyConflict` (vstup už nesedí),
 * takže se zapomenuté znovu nezapíše.
 *
 * Akce, která text k zapomenutí nese jen někdy, má užší značku {@see ForgettableRecordInput}
 * a {@see self::clearRecord()}: vstupy jejích ostatních záznamů zůstávají (#907).
 */
final class InvocationInput
{
    private const array REJECTED = [Outcome::Rejected, Outcome::RejectedHardLimit, Outcome::RejectedSignature];

    /**
     * Volá se uvnitř akce (`$context`) vlastníka, kterému záznam patří. Záznam jiného typu než
     * `$type` nechá být.
     *
     * @param  class-string<Action>  $type
     *
     * @throws LogicException typ nenese {@see ForgettableInput}
     */
    public static function clear(ActionContext $context, string $invocationId, string $type): void
    {
        self::assertForgettable($type);
        self::emptied($context, $type, fn (Builder $attempt) => $attempt->where('id', $invocationId)->orWhereIn('outcome', self::rejected()));
    }

    /**
     * Vyprázdní vstupy všech záznamů typu `$type` u vlastníka běžící akce, ať skončily jakkoli (#1570). Pro text bez vazby
     * na člověka (shrnutí, věta o změnách, hledání): při výmazu kohokoli ve firmě mizí celý (ADR 0040).
     *
     * @param  class-string<Action>  $type
     *
     * @throws LogicException typ nenese {@see ForgettableInput}
     */
    public static function clearAll(ActionContext $context, string $type): void
    {
        self::assertForgettable($type);
        self::emptied($context, $type);
    }

    /**
     * Vyprázdní historické dávky citlivého vstupu jednoho aktéra ve firmě (#236).
     * Záznam i idempotence zůstanou; starý vstup se už nedá přehrát.
     *
     * @param  class-string<Action>  $type
     */
    public static function clearForActor(ActionContext $context, string $type, string $actorId): void
    {
        self::assertForgettable($type);
        self::emptied($context, $type, fn (Builder $attempt) => $attempt->where('actor_id', $actorId)->where('id', '<>', $context->invocationId));
    }

    /**
     * Užší vyprázdnění pro akci se značkou {@see ForgettableRecordInput}: jen záznam
     * `$invocationId` a odmítnuté pokusy se stejným idempotenčním klíčem, tedy dřívější pokusy
     * o totéž. Ostatní záznamy typu `$type`, i odmítnuté, nechá být. Jinak platí totéž co pro
     * {@see self::clear()}.
     *
     * `$result` přepíše jmenovaná pole výsledku záznamu `$invocationId`: výsledek smí nést
     * hodnotu, ze které jde zapomenutý vstup odvodit (otisk obsahu), a ta se nahradí hodnotou
     * po zapomenutí. Ostatní pole výsledku, výsledek i důvod zůstávají.
     *
     * @param  class-string<Action>  $type
     * @param  array<string, mixed>  $result
     *
     * @throws LogicException typ nenese {@see ForgettableRecordInput}
     */
    public static function clearRecord(ActionContext $context, string $invocationId, string $type, array $result = []): void
    {
        if (! is_a($type, ForgettableRecordInput::class, true)) {
            throw new LogicException("Vstup záznamu příkazu {$type} vyprázdnit nejde: akce nenese ForgettableRecordInput.");
        }
        $owner = Owner::of($context->actor);

        self::emptied($context, $type, fn (Builder $attempt) => $attempt->where('id', $invocationId)->orWhere(
            fn (Builder $earlier) => $earlier->whereIn('outcome', self::rejected())
                ->where('idempotency_key', fn (Builder $key) => $key->from($owner->invocationTable, 'record')->where('record.id', $invocationId)->select('record.idempotency_key')),
        ));

        if ($result !== []) {
            DB::update(
                "update {$owner->invocationTable} set result = result || ?::jsonb, updated_at = ? where id = ? and {$owner->column} = ? and command_type = ?",
                [json_encode($result, JSON_THROW_ON_ERROR), now(), $invocationId, $owner->id, $type],
            );
        }
    }

    /**
     * Redakce při výmazu člověka (#1570): ve vstupech záznamů typu `$type` u vlastníka běžící akce nahradí pole
     * {@see PersonalInput::personalInput()} hodnotou `null`. Ostatní pole, výsledek i důvod zůstávají; důvod zmizí jen u akce
     * se značkou {@see PersonalReason}. Záznam se pozná
     * podle ID věci, které nese: ve vstupu (`$byInput`, vlastnost akce => ID) nebo ve výsledku (`$byResult`, klíč
     * výsledku => ID); stačí jedna shoda. Pole uvnitř vložené akce se píše s tečkou (`change.personId`). Platí pro každý
     * výsledek příkazu, i odmítnutý a rozpracovaný pokus. ID se porovnávají malými písmeny (ID od modelu, jako
     * v {@see InvocationHistory}).
     *
     * Opakování provedeného příkazu se stejným klíčem pak skončí `IdempotencyKeyConflict` (vstup už nesedí), jako
     * u {@see self::clear()}. Neprovedený příkaz, jehož zákazník je vymazaný, se pozná i bez textu a dopadne stejně
     * ({@see self::afterRefusal()}).
     *
     * `$result` jmenuje pole výsledku, která nesou tytéž údaje (jméno před změnou); nahradí se taky `null`, chybějící se
     * nepřidá. `$unlinked` přidá odmítnuté pokusy, jejichž výsledek nemá žádný z klíčů `$byResult`: nic neprovedly
     * a nejde z nich poznat, čí údaje nesou, stejně jako u {@see self::clear()}. `$during` redakci omezí na záznamy
     * z období, kdy věc člověku patřila. `$source` je pole vstupu (s tečkou jako výš) s ID karty, ze které příkaz vznikl:
     * text je tak starý jako karta, takže se do období počítá podle ní, a ne podle toho, kdy ji řemeslník schválil.
     *
     * @param  class-string<PersonalInput>  $type
     * @param  array<string, list<string>>  $byInput
     * @param  array<string, list<string>>  $byResult
     * @param  list<string>  $result
     * @param  literal-string|null  $source
     */
    public static function redact(ActionContext $context, string $type, array $byInput, array $byResult = [], array $result = [], bool $unlinked = false, InvocationPeriod $during = new InvocationPeriod, ?string $source = null): void
    {
        $owner = Owner::of($context->actor);
        $redacted = Jsonb::encode(array_fill_keys($type::personalInput(), null));

        // Bez jediného odkazu se nerediguje nic.
        $which = ['false'];
        $ids = [];
        foreach (['input' => $byInput, 'result' => $byResult] as $column => $references) {
            foreach ($references as $key => $things) {
                $which[] = "lower({$column}#>>cast(? as text[])) = any(cast(? as text[]))";
                array_push($ids, '{'.str_replace('.', ',', $key).'}', '{'.implode(',', array_map(strtolower(...), $things)).'}');
            }
        }
        if ($unlinked) {
            $which[] = 'outcome = any(cast(? as text[])) and not jsonb_exists_any(result, cast(? as text[]))';
            array_push($ids, '{'.implode(',', self::rejected()).'}', '{'.implode(',', array_keys($byResult)).'}');
        }
        [$within, $bounds] = $during->condition($source === null ? 'id' : "coalesce(cast(input#>>string_to_array('{$source}', '.') as uuid), id)");
        // Jen pole, která výsledek má: odmítnutý pokus je nemá a jeho výsledek se nemění. Prázdný výsledek je v databázi
        // pole `[]`, ne objekt, a sloučení by do něj přidalo prvek.
        $kept = "case when jsonb_typeof(result) = 'object' then result || coalesce((select jsonb_object_agg(field, null::text) from unnest(cast(? as text[])) as field where jsonb_exists(result, field)), '{}'::jsonb) else result end";

        [$forgotten, $holdsReason] = is_a($type, PersonalReason::class, true) ? ['reason = null, ', ' or reason is not null'] : ['', ''];

        // Už redigované záznamy nechá být: další výmaz jim nepřepisuje `updated_at`. Výsledek provedeného příkazu se rediguje
        // vždy zároveň se vstupem; sám redigovaný vstup má jen neprovedený příkaz a ten ve výsledku údaje nenese.
        DB::update(
            "update {$owner->invocationTable} set {$forgotten}input = input || cast(? as jsonb), result = {$kept}, updated_at = ?
                where {$owner->column} = ? and command_type = ? and (not (input @> cast(? as jsonb)){$holdsReason}) and (".implode(' or ', $which).") and {$within}",
            [$redacted, '{'.implode(',', $result).'}', now(), $owner->id, $type, $redacted, ...$ids, ...$bounds],
        );
    }

    /**
     * Uloží u právě neprovedeného příkazu vstup podle {@see self::afterRefusal()} a výsledek vrátí; volá jen `Actions::run`.
     * Důvod, který cituje obsah ({@see PersonalReason}), se u vymazaného neuloží, volající ho ale dostane.
     * Zákazníka akce tu zamkne sdíleně: souběžný výmaz počká a příkaz najde, nebo se čeká na něj a text se neuloží.
     */
    public static function forgetRefused(Actor $actor, Action $action, Result $result): Result
    {
        if ($result->ok()) {
            return $result;
        }
        $input = InvocationLog::input($action);
        $code = $result->data['code'] ?? null;
        $kept = self::afterRefusal($action, $input, $code, lock: true);
        $changes = [
            ...($kept === $input ? [] : ['input' => $kept]),
            ...($action instanceof PersonalReason && self::ofErased($action, $code, lock: true) ? ['reason' => null] : []),
        ];
        if ($changes !== []) {
            $owner = Owner::of($actor);
            DB::table($owner->invocationTable)->where($owner->column, $owner->id)->where('id', $result->invocationId)->update($changes);
        }

        return $result;
    }

    /**
     * Vstup, jaký smí v záznamu zůstat, když příkaz neprošel (#1570). U vymazaného člověka by jeho text v záznamu zůstal
     * napořád: výmaz už proběhl a opakovaný nic nedělá. Po odmítnutí {@see UnmergedPerson::ERASED} se proto redigují pole
     * {@see PersonalInput} a vstup se značkou {@see ForgettableInput} nebo {@see ForgettableRecordInput} se vyprázdní celý.
     * Příkaz může skončit i dřív, než výmaz pozná (chybí podpis, pevná hranice, neplatná hodnota, nabídka už uzavřená):
     * pole {@see PersonalInput} se proto redigují vždy, když je zákazník akce ({@see ConcernsCustomer}) vymazaný.
     * Rediguje se i příkaz, u kterého zákazníka zjistit nejde: jeho věc ve firmě není, takže ji mohl smazat výmaz
     * (dokument, #2297), a příkaz bez zákazníka, který skončil {@see MissingAggregate}. Jinak se vstup nemění.
     * Akce se značkou {@see ForgetsRefusedInput} vstup po neúspěchu nenechá nikdy, ať skončila jakkoli (#1636).
     */
    public static function afterRefusal(Action $action, string $input, mixed $code, bool $lock = false): string
    {
        if ($action instanceof ForgetsRefusedInput) {
            return '{}';
        }
        if ($code === UnmergedPerson::ERASED && ($action instanceof ForgettableInput || $action instanceof ForgettableRecordInput)) {
            return '{}';
        }
        if (! $action instanceof PersonalInput || ! self::ofErased($action, $code, $lock)) {
            return $input;
        }
        /** @var stdClass $kept Objekt, ne pole: prázdný objekt uvnitř vstupu zůstane objektem. */
        $kept = json_decode($input, flags: JSON_THROW_ON_ERROR);
        foreach ($action::personalInput() as $field) {
            $kept->{$field} = null;
        }

        return Jsonb::encode($kept);
    }

    /** Týká se neprovedený příkaz vymazaného? Pravidlo popisuje {@see self::afterRefusal()}. */
    private static function ofErased(Action $action, mixed $code, bool $lock): bool
    {
        return $code === UnmergedPerson::ERASED
            || ($action instanceof ConcernsCustomer ? self::customerGone($action, $lock) : $code === MissingAggregate::CODE);
    }

    /** Je zákazník akce vymazaný, nebo ho zjistit nejde, protože věc akce ve firmě není? Akce nad místností bez člověka ne. */
    private static function customerGone(ConcernsCustomer $action, bool $lock): bool
    {
        try {
            $customerId = $action->customerId();
            $customer = match (true) {
                $customerId === null => null,
                $lock => UnmergedPerson::shareCurrent($customerId),
                default => AggregateLookup::find(Person::class, PersonCustomer::of($customerId)),
            };
        } catch (ModelNotFoundException) {
            return true;
        } catch (Rejection) {
            return false;
        }

        return $customer?->erased_at !== null;
    }

    /** @param  class-string<Action>  $type */
    private static function assertForgettable(string $type): void
    {
        if (! is_a($type, ForgettableInput::class, true)) {
            throw new LogicException("Vstup příkazu {$type} vyprázdnit nejde: akce nenese ForgettableInput.");
        }
    }

    /**
     * Vyprázdní vstup záznamů typu `$type` u vlastníka běžící akce, které vybere `$which`; bez něj všech.
     *
     * @param  class-string<Action>  $type
     * @param  (Closure(Builder): mixed)|null  $which
     */
    private static function emptied(ActionContext $context, string $type, ?Closure $which = null): void
    {
        $owner = Owner::of($context->actor);

        // Už vyprázdněné záznamy nechá být: další zapomenutí jim nepřepisuje `updated_at`.
        $attempts = DB::table($owner->invocationTable)
            ->where($owner->column, $owner->id)
            ->where('command_type', $type)
            ->whereRaw("input <> '{}'::jsonb");
        if ($which !== null) {
            $attempts->where($which);
        }
        $attempts->update(['input' => '{}', 'updated_at' => now()]);
    }

    /** @return list<string> */
    private static function rejected(): array
    {
        return array_map(fn (Outcome $outcome) => $outcome->value, self::REJECTED);
    }
}
