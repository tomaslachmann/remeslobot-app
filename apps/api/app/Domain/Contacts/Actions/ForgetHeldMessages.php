<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Support\Tenancy\UserContext;
use LogicException;

/**
 * Smaže zprávy zadržené z čísla (#238): po „Je to zákazník“ je systém předtím doručí do rozhovoru, po „Je to soukromé“
 * (`$private`) se smažou nepřečtené a číslo dostane výslovné soukromé označení řemeslníka, který odpověděl. Označení platí
 * i u člena, který mezitím přístup ke kontaktům vypnul: řekl ho sám. Vstup nese číslo, proto se hned vyprázdní.
 */
final readonly class ForgetHeldMessages implements Action, CustomerNever, ForgettableInput, FreeForUser
{
    /** @param  string  $phone  číslo v E.164 */
    public function __construct(public string $phone, public bool $private = false) {}

    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ($this->private ? ActorKind::Tradesman : ActorKind::System)) {
            throw new LogicException('Soukromé číslo potvrzuje řemeslník, doručené zprávy uklízí systém.');
        }
        Contacts::lock();
        if ($this->private) {
            $userId = (string) $context->actor->id;
            // Označení verzi synchronizace neposouvá: otisky z telefonu se nemění a telefon tuhle odpověď sám nečte.
            UserContext::run($userId, fn () => Contacts::markPrivate(Contacts::memberId(), app(ContactKeys::class)->hash($userId, $this->phone)));
        }
        $deleted = Contacts::held()->where('phone', $this->phone)->delete();
        InvocationInput::clear($context, $context->invocationId, self::class);

        return ['deleted' => $deleted];
    }
}
