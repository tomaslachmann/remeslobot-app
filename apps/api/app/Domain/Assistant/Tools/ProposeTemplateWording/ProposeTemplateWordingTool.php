<?php

namespace App\Domain\Assistant\Tools\ProposeTemplateWording;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\ToneBrief;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetTemplateWording\SetTemplateWordingCommand;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\TemplateWordings\TemplateWordings;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;

/**
 * Návrh znění šablony `propose_template_wording` (#56): řemeslník řekne, jak má firma zákazníkům psát („zákazníkům
 * tykám“, „nikdy upomínka, vždy připomínka“), a Bára šablonu převede do jeho tónu jednou, tady. Tón sám je dohoda druhu
 * `tone` ({@see ToneBrief}), podle které Bára zákazníkům píše; znění šablony je její převod, ne druhá definice tónu:
 * výpis proto nese i tón, který pro firmu platí. Bez `text` vrátí
 * šablony, které znění firmy připouštějí, s výchozím a platným zněním: jiné podklady k šablonám model nemá. S `text`
 * založí kartu s celým zněním; platit začne až po souhlasu ({@see SetTemplateWordingCommand}) a pak ho kód posílá bez
 * modelu, jen s hodnotami z tvrzení. Jen v režimu řemeslník.
 */
final readonly class ProposeTemplateWordingTool implements TurnTool
{
    public const string NAME = 'propose_template_wording';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** TODO(#746): text pro model bez evalu. */
    private const string WITHDRAWN = 'Tohle znění už zákazníkům chodí, není co měnit. Čekající kartu s jiným zněním jsem stáhla, ať ji řemeslník omylem neschválí; nic dalšího nenavrhuj.';

    /** Nová karta nahradí čekající kartu téže šablony. */
    private const array REPLACING = ['template'];

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Zprávy, které zákazníkům chodí bez tebe podle pevného znění (šablony), převede do tónu, na kterém jste se s řemeslníkem dohodli. '
        .'Tón je dohoda (propose_rule, druh tone): když řemeslník řekne nově, jak má firma zákazníkům psát, navrhni nejdřív dohodu a potom tímhle nástrojem znění šablon, ať tvoje zprávy i šablony píšou stejně. '
        .'Nejdřív zavolej bez text: dostaneš tón, který pro firmu platí, a šablony s výchozím a platným zněním. '
        .'Pak pro každou šablonu, které se tón týká, pošli template_id a text: celé nové znění. Měň jen tón a slova podle řemeslníka, smysl nech a žádnou částku, datum ani adresu nepřidávej. '
        .'Zástupná místa ve složených závorkách ({quote}) nech přesně, každé jednou a ve stejném pořadí; hodnoty za ně dosadí kód. Řemeslníkovi o zástupných místech nepiš, na kartě uvidí hotovou ukázku. Pozdrav ani podpis nepřidávej. '
        .'Prázdný text vrátí šabloně výchozí znění. Platit začne až po souhlasu řemeslníka, do té doby chodí dosavadní znění. '.CardAnswerHints::ON_CARD_OR_HERE;

    public function __construct(private CommandCards $cards, private SetTemplateWordingCommand $command, private MessageTemplates $templates, private TemplateWordings $wordings, private ToneBrief $tone) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'template_id' => ['type' => 'string', 'description' => 'Šablona z výpisu tohoto nástroje. Bez ní a bez text vrátí výpis.'],
                'text' => ['type' => 'string', 'maxLength' => TemplateWordings::MAX_LENGTH, 'description' => 'Celé nové znění se zástupnými místy; prázdné vrátí výchozí. Bez tohoto pole nástroj jen vypíše šablony.'],
            ],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $template = $call->input['template_id'] ?? null;
        $text = $call->input['text'] ?? null;
        if (! is_string($template) || ! is_string($text)) {
            return new ToolOutcome(json_encode(CompanyContext::run($run->turn->companyId, fn (): array => ['tone' => $this->tone->company(CarbonImmutable::now()), 'templates' => $this->listed()]), StrictSchema::JSON_FLAGS));
        }

        return $this->cards->raiseUnlessUnchanged($call, $run, SetTemplateWordingCommand::NAME, function (SubjectRef $subject) use ($template, $text): Deferral|Rejection {
            $input = ['template' => $template, 'text' => trim($text)];
            try {
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return $rejection;
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SetTemplateWordingCommand::NAME, $input));
        }, self::FAILED, self::NOT_PROPOSED, self::WITHDRAWN, self::REPLACING, ['template' => [$template]]);
    }

    /**
     * Šablony se zněním, které firma smí změnit: výchozí znění, ukázkové hodnoty zástupných míst
     * (ať model ví, jaký kus věty za ně přijde), a když firma schválila vlastní znění, i to.
     *
     * @return list<array{template_id: string, about: string, default: string, samples: array<string, string>, approved?: string}>
     */
    private function listed(): array
    {
        $offered = array_filter($this->templates->all(), fn (MessageTemplate $template): bool => $template->pattern() !== null);

        return array_values(array_map(function (MessageTemplate $template): array {
            $approved = $this->wordings->approved($template);

            return ['template_id' => $template->name(), 'about' => $template->noticeLabel(), 'default' => (string) $template->pattern(), 'samples' => $template->samples(), ...($approved === null ? [] : ['approved' => $approved])];
        }, $offered));
    }
}
