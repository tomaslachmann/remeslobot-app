<?php

namespace App\Domain\Proposals\Commands\MergePersons;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Řemeslník potvrdil, že dva záznamy jsou jeden člověk (#1113, zakladatel 16. 11. 2026: „Bára navrhne, vy
 * potvrdíte“; návrh zakládá nástroj parťáka `propose_person_merge`). Po „ano“ sloučí `{from_person_id}` do
 * `{into_person_id}` stejná akce se všemi kroky sloučení ({@see MergePersons}) za řemeslníka, který souhlasil.
 * Parťák sám nesloučí nikdy: akce je vždy na potvrzení a jen pro řemeslníka (`AlwaysConfirm`, `tradesman_only`).
 *
 * Text karty skládá ze vstupu ({@see ComposesText}): oba lidé se jménem a kontaktem z databáze a jméno, které
 * zůstane (výsledného, když ho nemá, sloučeného; jako krok lidí), takže karta nemůže říkat jiné lidi, než
 * jaké se sloučí. Kdo je kdo, posoudil model (ADR 0041), kód shodu nehádá. Sloučení je firmy, ne subjektu návrhu.
 *
 * Člověka, kterého mezitím sloučili do jiného, odmítne už {@see validate()} (`person_merged`), po schválení
 * akce (`person_already_merged`) a návrh skončí „neprovedeno“.
 *
 * Nezodpovězené zprávy sloučeného přejdou k výslednému mimo vstup tahu (`excluded_from_turn`, #1112). Aby se neztratily
 * bez stopy (kritérium S3 z review #1307), řekne je věta souhlasu ({@see ReportsOutcome}): kdy přišly a u koho jsou.
 *
 * TODO(#296): věta karty (obsah návrhu) i doplněk věty souhlasu (záznam rozhovoru řemeslníka) jsou kopie osobních
 * údajů; výmaz člověka je musí smazat.
 */
final readonly class MergePersonsCommand implements ComposesText, LabelsKind, ReportsOutcome
{
    public const string NAME = 'merge_persons';

    /** Karta: oba lidé a jméno, které zůstane. */
    private const string CARD = 'Jsou %s a %s jeden člověk? Mám je sloučit? Kontakty, zakázky, termíny a zprávy budou u jednoho%s.';

    private const string KEPT_NAME = ' se jménem %s';

    /** Doplněk věty souhlasu: kdy nezodpovězené zprávy přišly a u koho teď jsou. */
    private const string UNANSWERED = 'Ze sloučeného záznamu zůstaly bez odpovědi zprávy (%s), teď jsou u %s.';

    private const string UNANSWERED_ONE = 'Ze sloučeného záznamu zůstala bez odpovědi zpráva (%s), teď je u %s.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'sloučení lidí';
    }

    public function text(array $input): ?string
    {
        try {
            [$from, $into] = self::persons($input);
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }
        $kept = $into->display_name ?? $from->display_name;

        return sprintf(self::CARD, $from->cardLabel(), $into->cardLabel(), $kept === null ? '' : sprintf(self::KEPT_NAME, $kept));
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['from_person_id', 'into_person_id'], [], 'invalid_payload');
        try {
            [$from, $into] = self::persons($input);
        } catch (ModelNotFoundException) {
            // Člověk jiné firmy pod RLS neexistuje.
            throw new Rejection('invalid_payload', 'Člověk ke sloučení ve firmě není.');
        }
        if ($from->id === $into->id) {
            throw new Rejection('same_person', 'Člověka nejde sloučit se sebou samým.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{from_person_id: string, into_person_id: string} $input */
        $input = $command->input;

        return $this->actions->run($actor, new MergePersons($input['from_person_id'], $input['into_person_id']), $command->idempotencyKey);
    }

    public function outcomeNote(Result $result): ?string
    {
        $ids = $result->data['unanswered_ids'] ?? [];
        $into = $result->data['person_id'] ?? null;
        if (! is_array($ids) || $ids === [] || ! is_string($into)) {
            return null;
        }
        $timezone = Company::query()->findOrFail(CompanyContext::active())->timezone;
        $times = RoomMessage::query()->whereIn('id', $ids)->orderBy('created_at')->orderBy('id')->pluck('created_at')
            ->map(fn (mixed $at): string => SpokenTime::of(CarbonImmutable::parse(is_string($at) || $at instanceof DateTimeInterface ? $at : null), $timezone))->all();
        if ($times === []) {
            return null;
        }
        $who = Person::query()->with('identifiers')->findOrFail($into)->cardLabel();

        return sprintf(count($times) === 1 ? self::UNANSWERED_ONE : self::UNANSWERED, implode('; ', $times), $who);
    }

    /**
     * Oba lidé ze vstupu s identifikátory, sloučený odmítnutý (`person_merged`); ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: Person, 1: Person}
     *
     * @throws Rejection|ModelNotFoundException
     */
    private static function persons(array $input): array
    {
        $persons = array_map(
            fn (string $field): Person => UnmergedPerson::find((string) PayloadFields::id($input, $field, 'invalid_payload'))->loadMissing('identifiers'),
            ['from_person_id', 'into_person_id'],
        );

        return [$persons[0], $persons[1]];
    }
}
