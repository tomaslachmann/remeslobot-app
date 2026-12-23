<?php

namespace App\Domain\Proposals\Commands\SetTemplateWording;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\TemplateWordings\SetTemplateWording;
use App\Domain\Rooms\Outbound\TemplateWordings\TemplateWordings;

/**
 * Karta se zněním šablony zprávy (#56): Bára převedla šablonu do tónu řemeslníka (tykání, „připomínka“) a řemeslník
 * vidí celé znění, jak bude chodit zákazníkům, se zástupnými místy hodnot. Zapíše se až po souhlasu
 * ({@see SetTemplateWording}) a platí pro celou firmu. Prázdné znění vrátí šablonu k výchozímu. Bez podpisu zařízení
 * (jako oslovení: nastavení, žádné peníze).
 */
final readonly class SetTemplateWordingCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'set_template_wording';

    private const array FIELDS = ['template', 'text'];

    public function __construct(private Actions $actions, private MessageTemplates $templates, private TemplateWordings $wordings) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'znění zprávy zákazníkům';
    }

    public function text(array $input): ?string
    {
        try {
            [$template, $text] = $this->parsed($input);
        } catch (Rejection) {
            return null;
        }
        $label = $this->templates->get($template)->noticeLabel();

        return $text === '' ? "Vrátit {$label} zákazníkům k původnímu znění?" : "Psát zákazníkům {$label} takhle? „{$text}“";
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        $this->parsed($input);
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
        try {
            [$template, $text] = $this->parsed($command->input);
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }

        return $this->actions->run($actor, new SetTemplateWording($template, $text), $command->idempotencyKey);
    }

    /**
     * Šablona a znění ze vstupu; znění má stavbu, kterou šablona dovolí ({@see TemplateWordings::check()}).
     *
     * @param  array<string, mixed>  $input
     * @return array{string, string}
     *
     * @throws Rejection vstup nemá platný tvar
     */
    private function parsed(array $input): array
    {
        PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');
        $template = $input['template'];
        $text = is_string($input['text']) ? trim($input['text']) : null;
        if (! is_string($template) || $text === null || ! in_array($template, $this->templates->names(), true)) {
            throw new Rejection('invalid_payload', 'Taková šablona není.');
        }
        if ($this->templates->get($template)->pattern() === null) {
            throw new Rejection('wording_not_supported', 'Tahle šablona vlastní znění firmy nemá.');
        }
        if ($text !== '') {
            $this->wordings->check($this->templates->get($template), $text);
        }

        return [$template, $text];
    }
}
