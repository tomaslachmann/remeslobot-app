<?php

namespace App\Domain\Exports\Messages;

use App\Domain\Company\Company;
use App\Domain\Exports\CompanyExport;
use App\Domain\Rooms\Outbound\TemplateSubjects\TemplateSubject;
use App\Domain\Rooms\RoomMessage;

/** Předmět e-mailu s balíkem: „Podklady pro účetnictví za říjen 2026 – Hájek podlahy“. Měsíc je z exportu, který zpráva nese. */
final readonly class PackSentSubject implements TemplateSubject
{
    public function name(): string
    {
        return PackSentTemplate::NAME;
    }

    public function of(RoomMessage $message): string
    {
        $export = CompanyExport::query()->find($message->link_ref);

        return 'Podklady pro účetnictví'.($export === null ? '' : ' za '.PackClaim::of($export)->spokenMonth()).' – '.Company::current()->name;
    }
}
