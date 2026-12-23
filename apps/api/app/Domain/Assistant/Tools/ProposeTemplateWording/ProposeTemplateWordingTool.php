<?php

namespace App\Domain\Assistant\Tools\ProposeTemplateWording;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\TemplateWordings\TemplateWordings;
use App\Support\Tenancy\CompanyContext;

/**
 * Návrh znění šablony `propose_template_wording` (#56): řemeslník řekne, jak má firma zákazníkům psát („zákazníkům
 * tykám“, „nikdy upomínka, vždy připomínka“), a Bára šablonu převede do jeho tónu jednou, tady. Bez `text` vrátí
 * šablony, které znění firmy připouštějí, s výchozím a platným zněním: jiné podklady k šablonám model nemá. S `text`
 * založí kartu s celým zněním; platit začne až po souhlasu (příkaz `set_template_wording`) a pak ho kód posílá bez
 * modelu, jen s hodnotami z tvrzení. Jen v režimu řemeslník.
 */
final readonly class ProposeTemplateWordingTool implements TurnTool
{
    public const string NAME = 'propose_template_wording';

    /** Příkaz karty v registru odložených příkazů (`SetTemplateWordingCommand`). */
    private const string COMMAND = 'set_template_wording';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    private const string FAILED = 'Návrh nešel založit';

    /** Nová karta nahradí čekající kartu téže šablony. */
    private const array REPLACING = ['template'];

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Zprávy, které zákazníkům chodí bez tebe podle pevného znění (šablony), převede do tónu, jakým chce řemeslník zákazníkům psát (třeba tykání, nebo jiné slovo). '
        .'Volej, když řemeslník řekne, jak má firma zákazníkům psát. Nejdřív zavolej bez text: dostaneš šablony s výchozím a platným zněním. '
        .'Pak pro každou šablonu, které se jeho přání týká, pošli template_id a text: celé nové znění. Měň jen tón a slova podle řemeslníka, smysl nech. '
        .'Zástupná místa ve složených závorkách ({quote}) nech přesně, každé jednou a ve stejném pořadí; hodnoty za ně dosadí kód. Pozdrav ani podpis nepřidávej. '
        .'Prázdný text vrátí šabloně výchozí znění. Platit začne až po souhlasu řemeslníka, do té doby chodí dosavadní znění. '.CardAnswerHints::ON_CARD_OR_HERE;

    public function __construct(private CommandCards $cards, private DeferredCommands $commands, private MessageTemplates $templates, private TemplateWordings $wordings) {}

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
            return new ToolOutcome(json_encode(['templates' => CompanyContext::run($run->turn->companyId, fn (): array => $this->listed())], StrictSchema::JSON_FLAGS));
        }

        return $this->cards->raise($call, $run, function () use ($template, $text, $run): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $command = $this->commands->get(self::COMMAND);
            $input = ['template' => $template, 'text' => trim($text)];
            try {
                $command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral($subject, $command instanceof ComposesText ? (string) $command->text($input) : '', new CommandCall(self::COMMAND, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }

    /**
     * Šablony se zněním, které firma smí změnit: výchozí znění, a když firma schválila vlastní, i to.
     *
     * @return list<array{template_id: string, about: string, default: string, approved?: string}>
     */
    private function listed(): array
    {
        $offered = array_filter($this->templates->all(), fn (MessageTemplate $template): bool => $template->pattern() !== null);

        return array_values(array_map(function (MessageTemplate $template): array {
            $approved = $this->wordings->approved($template->name());

            return ['template_id' => $template->name(), 'about' => $template->noticeLabel(), 'default' => (string) $template->pattern(), ...($approved === null ? [] : ['approved' => $approved])];
        }, $offered));
    }
}
