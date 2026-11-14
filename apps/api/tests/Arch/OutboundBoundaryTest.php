<?php

use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\MessageTemplate;
use App\Domain\Rooms\Outbound\OutboundMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\Settings\OutboundSettingsLock;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate as TemplateModule;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\RenderedTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanText;
use App\Http\Controllers\Rooms\RoomController;
use Tests\Support\Arch\PhpFiles;

/*
 * Invariant odchozí zprávy (návrh §1.3): zprávu zákazníkovi skládá jen hranice CustomerOutbox
 * a obsah je šablona z kódu, schválená odpověď, nebo odpověď po kontrole. Šablona nesmí vzít volný text (třeba
 * výstup modelu) zvenku. Jediný volný text je ten, který řemeslník napsal sám (#180).
 */

/**
 * Proč třída není šablona s pevným textem: není `final`, nebo konstruktor bere text.
 *
 * @param  ReflectionClass<object>  $class
 * @return list<string>
 */
function templateViolations(ReflectionClass $class): array
{
    $violations = $class->isFinal() ? [] : ["{$class->getName()} není final"];

    foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
        $type = $parameter->getType();
        $types = $type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType ? $type->getTypes() : [$type];
        $names = array_map(fn (?ReflectionType $t) => $t instanceof ReflectionNamedType ? $t->getName() : 'mixed', $types);

        if (array_intersect($names, ['string', 'mixed', 'Stringable']) !== []) {
            $violations[] = "{$class->getName()}::\${$parameter->getName()} bere text";
        }
    }

    return $violations;
}

arch('odchozí zprávu zákazníkovi skládá jen hranice CustomerOutbox')
    ->expect(OutboundMessage::class)
    ->toOnlyBeUsedIn([CustomerOutbox::class, OutboundMessages::class, OutboundQueue::class, 'Tests']);

// Obsah ze šablony vzniká jen v registru šablon, který ověří tvrzení (#215); hranice ho jen přebírá.
arch('šablonu zprávy vykreslí jen registr MessageTemplates')
    ->expect(RenderedTemplate::class)
    ->toOnlyBeUsedIn([MessageTemplates::class, CustomerOutbox::class, OutboundMessage::class, 'Tests']);

// Text modelu jde zákazníkovi jen z `reply_customer` po tvrzeních a kontrole (invariant §1.3, #623).
arch('odpověď po kontrole skládá jen nástroj reply_customer')
    ->expect(CheckedReply::class)
    ->toOnlyBeUsedIn([ReplyCustomerTool::class, ToolOutcome::class, CustomerOutbox::class, OutboundMessage::class, OutboundMessages::class, 'Tests']);

// Schválenou odpověď skládá jen odložený příkaz, který před tím ověří tvrzení karty (#630).
arch('schválenou odpověď skládá jen příkaz customer_reply')
    ->expect(ApprovedReply::class)
    ->toOnlyBeUsedIn([CustomerReplyCommand::class, CustomerOutbox::class, OutboundMessage::class, OutboundMessages::class, 'Tests']);

// Volný text jde zákazníkovi jen od řemeslníka, který píše sám (#180); parťák ho složit nemůže.
arch('text řemeslníka skládá jen „Píšu sám“ za řemeslníka')
    ->expect(TradesmanText::class)
    ->toOnlyBeUsedIn([TradesmanMessages::class, CustomerOutbox::class, OutboundMessage::class, OutboundMessages::class, 'Tests']);

// „Píšu sám“ volá jen HTTP vstup řemeslníka (aktér z přihlášeného uživatele), nikdy parťák ani
// odložený příkaz s vyrobeným `Actor::tradesman` (review PR #463, S2).
arch('„Píšu sám“ volá jen HTTP vstup řemeslníka')
    ->expect(TradesmanMessages::class)
    ->toOnlyBeUsedIn([RoomController::class, 'Tests']);

// Zařazení zprávy (autor, původ, text) skládá jen modul odchozích zpráv za hranicí, takže
// `author: Tradesman` nikdo nepošle mimo „Píšu sám“ (review PR #463, 2. kolo, L5).
arch('zprávu do fronty zařazuje jen modul odchozích zpráv')
    ->expect(QueueMessage::class)
    ->toOnlyBeUsedIn([OutboundQueue::class, OutboundSettingsLock::class, 'Tests']);

// TODO(#215): starou základní třídu `MessageTemplate` odebere část 2.
test('šablony zpráv a jejich tvrzení jsou final třídy bez textu v konstruktoru', function () {
    $templates = array_values(array_filter(
        [...PhpFiles::classesUnder('app'), ...PhpFiles::classesUnder('tests/Support/Outbound')],
        fn (string $class) => class_exists($class) && array_any([MessageTemplate::class, TemplateModule::class, TemplateClaim::class], fn (string $type) => is_subclass_of($class, $type)),
    ));
    $violations = array_merge(...array_map(fn (string $class) => templateViolations(new ReflectionClass($class)), $templates));

    expect($templates)->not->toBe([])
        ->and($violations)->toBe([]);
});

test('test šablon umí selhat na šabloně s volným textem', function (object $template) {
    expect(templateViolations(new ReflectionClass($template)))->not->toBe([]);
})->with([
    'text v konstruktoru' => [new readonly class('Volný text')
    {
        public function __construct(public string $text) {}
    }],
    'text v unii' => [new readonly class(null)
    {
        public function __construct(public string|int|null $text) {}
    }],
    'bez typu' => [new readonly class('x')
    {
        public function __construct(public mixed $text) {}
    }],
]);
