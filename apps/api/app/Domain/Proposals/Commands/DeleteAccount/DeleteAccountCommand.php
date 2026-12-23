<?php

namespace App\Domain\Proposals\Commands\DeleteAccount;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Exports\AnnounceExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Proposals\Commands\AccountDeletion\RaiseCardAfterExport;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Users\Actions\RequestAccountDeletion;
use App\Domain\Users\Deletion\AccountDeletion;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Karta „Smazat účet?“ (#323, story #72): po souhlasu s podpisem zařízení je účet ke smazání ({@see RequestAccountDeletion}).
 * Účet patří uživateli, ne firmě, takže příkaz běží za člena, který souhlasil; karta je v jeho rozhovoru.
 *
 * Text platí v každé firmě uživatele stejně: komu se smaže celá firma a komu jen přístup, se do konce lhůty může změnit
 * (přibude nebo odejde kolega). Vstup je den smazání, kdyby řemeslník souhlasil hned ({@see self::input()}). Lhůta běží
 * od souhlasu, takže souhlas v pozdější den ho jen posune dál; přesný den pak říká e-mail a karta obnovení.
 */
final readonly class DeleteAccountCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'delete_account';

    public const string TEXT = 'Smazat účet? Hned tě odhlásím ze všech zařízení a %s se smaže všechno: zakázky, zákazníci, zprávy, nabídky i faktury. '
        .'Do té doby účet obnovíš tím, že se přihlásíš a potvrdíš obnovení. Firma, ve které je ještě někdo další, zůstane a smaže se jen tvůj přístup.';

    /** Souhlas přišel, když se data ke stažení ještě připravují (export spuštěný ze Šuplíku při čekající kartě). */
    public const string EXPORT_RUNNING = 'export_running';

    public const string EXPORT_RUNNING_TEXT = 'Účet se zatím nemaže, data ke stažení se ještě připravují. Až půjdou stáhnout, zeptám se znovu. Kdyby se to nepovedlo, dám ti vědět.';

    private const array FIELDS = ['erase_on'];

    public function __construct(private Actions $actions) {}

    /** @return array{erase_on: string} vstup karty založené teď, ve firmě z kontextu */
    public static function input(): array
    {
        return ['erase_on' => (string) Company::current()->timezone->localDate(AccountDeletion::endOf(CarbonImmutable::now()))];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'smazání účtu';
    }

    public function text(array $input): ?string
    {
        try {
            return sprintf(self::TEXT, SpokenTime::date(self::eraseOn($input)));
        } catch (Rejection) {
            return null;
        }
    }

    /** @throws Rejection neplatný vstup, karta mimo rozhovor řemeslníka, účet už ke smazání je */
    public function validate(array $input, SubjectRef $subject): void
    {
        self::eraseOn($input);
        if ($subject->type !== ConversationSubject::NAME) {
            throw new Rejection('invalid_subject', 'Smazání účtu patří do rozhovoru řemeslníka.');
        }
        if (AccountDeletion::of($subject->id) !== null) {
            throw RequestAccountDeletion::pending();
        }
    }

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::user($command->approvedBy);
    }

    /** Dokud se připravují data ke stažení, účet se nemaže: karta přijde znovu, až budou hotová; když se nepovedou, přijde oznámení ({@see AnnounceExport::failed()}). */
    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        $export = CompanyContext::run($command->companyId, fn (): ?CompanyExport => CompanyExport::newest());
        if ($export?->running() === true) {
            RaiseCardAfterExport::dispatch($command->companyId, $command->approvedBy, $export->id)->afterCommit();

            return Result::rejected(new Rejection(self::EXPORT_RUNNING, self::EXPORT_RUNNING_TEXT));
        }

        return $this->actions->run($actor, RequestAccountDeletion::fromApproved($command), $command->idempotencyKey, $command->signature);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection vstup není den smazání
     */
    private static function eraseOn(array $input): LocalDate
    {
        PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');
        try {
            return LocalDate::fromString(PayloadFields::text($input, 'erase_on', 'invalid_payload'));
        } catch (InvalidArgumentException) {
            throw new Rejection('invalid_payload', 'Den smazání účtu není platné datum.');
        }
    }
}
