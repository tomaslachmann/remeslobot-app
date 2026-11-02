<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\Events\PhoneRegionChanged;
use App\Domain\Company\Membership;
use App\Domain\Company\MembershipRole;
use App\Domain\Company\MembershipState;
use libphonenumber\PhoneNumberUtil;
use LogicException;

final readonly class SetPhoneRegion implements Action
{
    public function __construct(public string $region, public int $expectedVersion) {}

    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id === null
            || ! Membership::query()->where('user_id', $context->actor->id)
                ->where('role', MembershipRole::Owner->value)
                ->where('state', MembershipState::Active->value)->exists()) {
            throw new LogicException('Telefonní region mění jen aktivní vlastník firmy.');
        }
        if (! in_array($this->region, PhoneNumberUtil::getInstance()->getSupportedRegions(), true)) {
            throw new Rejection('invalid_phone_region', 'Neplatný telefonní region; použijte podporovaný kód velkými písmeny.');
        }
        $company = LockedAggregate::find(Company::class, $context->companyId());
        AggregateVersion::expect($company, $this->expectedVersion);
        if ($company->phone_region === $this->region) {
            return ['version' => $company->version];
        }
        AggregateVersion::advance($company, $this->expectedVersion);
        $company->update(['phone_region' => $this->region]);
        $context->record(PhoneRegionChanged::class, $company->id, ['version' => $company->version]);

        return ['version' => $company->version];
    }
}
