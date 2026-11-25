<?php

namespace App\Domain\Costs;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Membership;
use App\Domain\Costs\Actions\RecordCost;

/**
 * Odkud náklad vznikl, i když se k němu později připojí doklad.
 * Hodnoty hlídá CHECK costs_origin_check.
 */
enum CostOrigin: string
{
    case ReceiptPhoto = 'receipt_photo';
    case Spoken = 'spoken';

    public function requiresFile(): bool
    {
        return $this === self::ReceiptPhoto;
    }

    /**
     * Ověří oprávnění a pravidla původu a určí datum nákupu.
     *
     * @throws Rejection
     */
    public function admit(RecordCost $cost, ActionContext $context, ?string $description): ?string
    {
        return match ($this) {
            self::ReceiptPhoto => self::admitReceipt($cost, $context),
            self::Spoken => self::admitSpoken($cost, $context, $description),
        };
    }

    /**
     * Údaje z výslovného pokynu, který má před zápisem určitou částku a měnu.
     *
     * @throws Rejection
     */
    private static function admitSpoken(RecordCost $cost, ActionContext $context, ?string $description): string
    {
        $actor = $context->actor;
        if (! $actor->actsForUser() || $actor->id === null || Membership::activeFor($actor->id) === null) {
            throw new Rejection('user_required', 'Náklad z věty se zapisuje za uživatele téhle firmy.');
        }
        if ($cost->fileId !== null || $cost->vatAmount !== null || $cost->supplier !== null || $cost->unclear !== []) {
            throw new Rejection('invalid_spoken_cost', 'Náklad z věty se zapisuje bez fotky, dodavatele, DPH a nejasných údajů.');
        }
        if ($cost->total === null || $cost->currency === null) {
            throw new Rejection('unclear_spoken_cost', 'Nejdřív se zeptej na nejasnou částku nebo měnu.');
        }
        self::assertSpokenDescription($description);

        return $cost->purchasedOn ?? (string) Company::current()->today();
    }

    /** @throws Rejection */
    public static function assertSpokenDescription(?string $description): void
    {
        if ($description === null || trim($description) === '' || mb_strlen(trim($description)) > RecordCost::DESCRIPTION_LIMIT) {
            throw new Rejection('invalid_description', 'Krátce popiš náklad podle slov řemeslníka (nejvýš '.RecordCost::DESCRIPTION_LIMIT.' znaků).');
        }
    }

    /**
     * Nejasný údaj je prázdný a prázdný údaj je nejasný; jen zakázka smí být prázdná i jasná (režie).
     *
     * @throws Rejection
     */
    private static function admitReceipt(RecordCost $cost, ActionContext $context): ?string
    {
        CompanyRoles::requireOwner($context);
        if (array_values(array_unique($cost->unclear)) !== $cost->unclear || array_diff($cost->unclear, RecordCost::CLARIFIABLE) !== []) {
            throw new Rejection('invalid_unclear', 'Nejasné údaje musí být různé kódy ze seznamu.', ['fields' => RecordCost::CLARIFIABLE]);
        }
        $values = ['supplier' => $cost->supplier, 'purchased_on' => $cost->purchasedOn, 'total' => $cost->total, 'currency' => $cost->currency];
        foreach ($values as $field => $value) {
            if (($value === null) !== in_array($field, $cost->unclear, true)) {
                throw new Rejection('invalid_unclear', "Údaj `{$field}` je buď vyplněný, nebo nejasný.");
            }
        }
        if ($cost->jobId !== null && in_array('job', $cost->unclear, true)) {
            throw new Rejection('invalid_unclear', 'Zakázka je buď vybraná, nebo nejasná.');
        }

        return $cost->purchasedOn;
    }
}
