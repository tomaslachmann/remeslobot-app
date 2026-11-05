<?php

namespace App\Http\Requests\Rooms;

use App\Domain\Company\MembershipRole;
use App\Http\Middleware\ActForCompany;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Před validací zakryje místnost i její vstupy všem kromě vlastníka firmy. */
abstract class OwnerRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        self::requireOwner($this);

        return true;
    }

    public static function requireOwner(Request $request): void
    {
        if (ActForCompany::role($request) !== MembershipRole::Owner) {
            throw new NotFoundHttpException;
        }
    }
}
