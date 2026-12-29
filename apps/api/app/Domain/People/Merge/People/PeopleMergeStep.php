<?php

namespace App\Domain\People\Merge\People;

use App\Domain\Actions\ActionContext;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\People\Events\PersonBillingDetailsChanged;
use App\Domain\People\Events\PersonNamed;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use App\Domain\People\Roles\RoleAssignment;

/**
 * Krok sloučení domény lidí (#1110): identifikátory, role, jméno s tvary, neověřené kontakty,
 * „mluvím jen já“ a zákaz kontaktu přejdou na výsledný záznam. Výsledný záznam ukládá; verzi
 * obou lidí posouvá jádro sloučení.
 *
 * - Identifikátor patří ve firmě nejvýš jednomu člověku, takže se jen přepíše jeho člověk.
 * - Role, kterou výsledný člověk už má, se nezdvojí; sloučenému nezůstane žádná.
 * - Jméno: vyhraje jméno výsledného záznamu s jeho tvary; když ho nemá, převezme se jméno
 *   sloučeného i s tvary a rodem (bez tvarů je doplní konzument {@see PersonNamed}).
 * - Neověřený kontakt: na druh vyhraje výsledný záznam; kontakt, který výsledný člověk má jako
 *   identifikátor, se zahodí (stejně jako v `RecordUnverifiedContact`).
 * - „Mluvím jen já“ a zákaz kontaktu platí, když je má aspoň jeden z nich.
 * - Fakturační údaje (#48) přejdou jen celé: výsledný si nechá své, když má aspoň jeden údaj; jinak
 *   převezme všechny údaje sloučeného. Nemíchají se, ať na dokladu není adresa jednoho a IČO druhého.
 */
final readonly class PeopleMergeStep implements MergeStep
{
    public const string NAME = 'people';

    public function name(): string
    {
        return self::NAME;
    }

    public function merge(ActionContext $context, Person $from, Person $into): void
    {
        PersonIdentifier::query()->where('person_id', $from->id)->update(['person_id' => $into->id]);
        self::moveRoles($from, $into);
        self::takeName($context, $from, $into);
        self::takeBillingDetails($context, $from, $into);
        $into->unverified_contacts = self::unverifiedContacts($from, $into);
        if ($from->reply_mode === ReplyMode::Silent) {
            $into->reply_mode = ReplyMode::Silent;
        }
        $into->contact_refused = $into->contact_refused || $from->contact_refused;
        // Přání kanálu (#1996): výsledný člověk si nechá svoje, bez přání převezme přání sloučeného (review #2021 L1).
        $into->preferred_channel ??= $from->preferred_channel;
        $into->save();
    }

    private static function moveRoles(Person $from, Person $into): void
    {
        $held = RoleAssignment::query()->where('person_id', $into->id)->toBase()->pluck('role')->all();
        RoleAssignment::query()->where('person_id', $from->id)->whereNotIn('role', $held)->update(['person_id' => $into->id]);
        RoleAssignment::query()->where('person_id', $from->id)->delete();
    }

    private static function takeName(ActionContext $context, Person $from, Person $into): void
    {
        if ($into->display_name !== null || $from->display_name === null) {
            return;
        }
        // S jménem i potvrzené oslovení (#56); má-li výsledný člověk jméno vlastní, platí jeho a oslovení sloučeného se nepřebírá.
        $into->fill(['display_name' => $from->display_name, ...$from->nameShapes(), 'vocative' => $from->vocative]);
        $into->knowGender($from->gender);
        $context->record(PersonNamed::class, $into->id);
    }

    private static function takeBillingDetails(ActionContext $context, Person $from, Person $into): void
    {
        $kept = BillingDetails::of($into);
        $taken = BillingDetails::of($from);
        if (! $kept->isEmpty() || $taken->isEmpty()) {
            return;
        }
        $taken->applyTo($into);
        foreach ($taken->changedFields($kept) as $field) {
            $context->record(PersonBillingDetailsChanged::class, $into->id, ['field' => $field]);
        }
    }

    /**
     * @return array<string, string>|null
     */
    private static function unverifiedContacts(Person $from, Person $into): ?array
    {
        $identifiers = PersonIdentifier::query()->where('person_id', $into->id)->get(['type', 'value_normalized']);
        $contacts = array_filter(
            ($into->unverified_contacts ?? []) + ($from->unverified_contacts ?? []),
            fn (string $value, string $type) => ! $identifiers->contains(fn (PersonIdentifier $identifier) => $identifier->type === $type && $identifier->value_normalized === $value),
            ARRAY_FILTER_USE_BOTH,
        );

        return $contacts === [] ? null : $contacts;
    }
}
