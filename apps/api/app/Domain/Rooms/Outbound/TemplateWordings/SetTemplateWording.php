<?php

namespace App\Domain\Rooms\Outbound\TemplateWordings;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;

/**
 * Firma schválila znění šablony zprávy (#56): text, který model převedl do tónu řemeslníka jednou, řemeslník ho viděl
 * celý a potvrdil. Kód hlídá jen stavbu ({@see TemplateWordings::check()}), tón nečte (ADR 0041). Prázdný text znění
 * zruší a šablona se vrátí k výchozímu. Bez očekávané verze: jediná hodnota „nastav na X“, poslední souhlas platí.
 */
final readonly class SetTemplateWording implements Action, ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, WithoutArea
{
    public function __construct(public string $template, public string $text) {}

    /** @throws Rejection `unknown_template`, `wording_not_supported`, `invalid_wording` */
    public function handle(ActionContext $context): array
    {
        $text = trim($this->text);
        app(TemplateWordings::class)->check($this->template, $text);
        $wording = TemplateWording::query()->where('template', $this->template)->lockForUpdate()->first();
        if ($text === '') {
            if ($wording !== null) {
                $wording->delete();
                $context->record(TemplateWordingChanged::class, $wording->id, ['template' => $this->template, 'approved' => false]);
            }

            return ['approved' => false];
        }
        if ($wording?->text === $text) {
            return ['approved' => true];
        }
        $wording ??= new TemplateWording(['template' => $this->template]);
        $wording->fill(['text' => $text])->save();
        $context->record(TemplateWordingChanged::class, $wording->id, ['template' => $this->template, 'approved' => true]);

        return ['approved' => true];
    }
}
