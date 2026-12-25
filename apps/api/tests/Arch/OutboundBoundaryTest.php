<?php

use App\Domain\Appointments\Releases\OffersTwoSlots;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\Outcome\ToolHandover;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\SendQuote\Card\QuoteSentCardPreview;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\JobTitle\ApprovedJobTitle;
use App\Domain\Quotes\Messages\Sent\JobTitle\ProposedJobTitle;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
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
use App\Domain\Rooms\RoomMessage;
use App\Http\Controllers\Rooms\RoomController;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Outbound\ContainerReader;
use Tests\Support\Outbound\VisitTime;

/*
 * Invariant odchozí zprávy (návrh §1.3): zprávu zákazníkovi skládá jen hranice CustomerOutbox
 * a obsah je šablona z kódu, schválená odpověď, nebo odpověď po kontrole. Šablona nesmí vzít volný text (třeba
 * výstup modelu) zvenku. Jediný volný text je ten, který řemeslník napsal sám (#180).
 */

/**
 * Typy jednoho parametru konstruktoru nebo vlastnosti; bez typu je to `mixed`.
 *
 * @return list<string>
 */
function parameterTypes(ReflectionParameter|ReflectionProperty $parameter): array
{
    $type = $parameter->getType();
    $types = $type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType ? $type->getTypes() : [$type];

    return array_values(array_map(fn (?ReflectionType $t) => $t instanceof ReflectionNamedType ? $t->getName() : 'mixed', $types));
}

/**
 * Proč třída není modul šablony (#215): není `final`, nebo má konstruktor s parametry. Modul je
 * bezstavový: hodnoty má jen z tvrzení. Že si nic nevezme ani mimo konstruktor (kontejner, model,
 * databáze), hlídá pravidlo `TEMPLATE_FORBIDDEN` níž.
 *
 * @param  ReflectionClass<object>  $class
 * @return list<string>
 */
function moduleViolations(ReflectionClass $class): array
{
    $violations = $class->isFinal() ? [] : ["{$class->getName()} není final"];

    foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
        $violations[] = "{$class->getName()}::\${$parameter->getName()}: modul šablony nemá parametry konstruktoru";
    }

    return $violations;
}

/**
 * Smí tvrzení šablony nést hodnotu typu `$type`? Číslo, ano/ne, výčet, čas, ID záznamu jako UUID (strukturovaný
 * identifikátor, ne text; #231, člen, v jehož kalendáři jsou nabízené časy), nebo jiné tvrzení; nic, co unese text.
 * Jediné výjimky jsou typy, ne text (#2004, dodatek ADR 0041): název zakázky schválený řemeslníkem ({@see ApprovedJobTitle}),
 * vyrobitelný jen ze schváleného příkazu, a název v náhledu karty ({@see ProposedJobTitle}); kdo je smí používat,
 * hlídají pravidla `toOnlyBeUsedIn` níž.
 */
function claimValueAllowed(string $type): bool
{
    return in_array($type, ['int', 'float', 'bool', 'null', ApprovedJobTitle::class, ProposedJobTitle::class], true)
        || enum_exists($type)
        || is_a($type, DateTimeInterface::class, true)
        || is_a($type, UuidInterface::class, true)
        || is_a($type, TemplateClaim::class, true);
}

/**
 * Proč třída není tvrzení šablony (#215): není `final`, nebo její vlastnost či parametr konstruktoru
 * má typ mimo bílou listinu ({@see claimValueAllowed()}). Text, pole ani cizí objekt (model, odpověď
 * po kontrole) neprojdou, ani když vlastnost plní továrna mimo konstruktor. Výčet má jen pevné
 * případy z kódu (jeho `name` a `value` nejsou text zvenku), proto se jeho vlastnosti nečtou.
 *
 * @param  ReflectionClass<object>  $class
 * @return list<string>
 */
function claimViolations(ReflectionClass $class): array
{
    $violations = $class->isFinal() ? [] : ["{$class->getName()} není final"];

    if ($class->isEnum()) {
        return $violations;
    }
    foreach ([...$class->getProperties(), ...($class->getConstructor()?->getParameters() ?? [])] as $carrier) {
        foreach (parameterTypes($carrier) as $type) {
            if (! claimValueAllowed($type)) {
                $violations[] = "{$class->getName()}::\${$carrier->getName()} nese {$type}";
            }
        }
    }

    return array_values(array_unique($violations));
}

/**
 * Co modul šablony ani tvrzení nesmí použít: kontejner, port modelu, fasády, databázi a každý
 * model aplikace (záznam může nést volný text).
 *
 * @return list<string>
 */
function templateForbidden(): array
{
    $models = array_values(array_filter(PhpFiles::classesUnder('app'), fn (string $class) => class_exists($class) && is_subclass_of($class, Model::class)));

    return ['App\\Domain\\Ai', 'Illuminate\\Support\\Facades', 'Illuminate\\Database', 'Illuminate\\Container', 'Illuminate\\Contracts\\Container', ...$models];
}

/**
 * Globální helpery, kterými by modul šablony sáhl na kontejner, konfiguraci, požadavek nebo
 * databázi mimo tvrzení. Pest `toUse` volání funkcí nevidí, proto je čte {@see PhpFiles::calledFunctions()}.
 *
 * @return list<string>
 */
function templateForbiddenFunctions(): array
{
    return ['app', 'resolve', 'config', 'cache', 'auth', 'session', 'request', 'event', 'dispatch', 'logger', 'view', 'validator'];
}

/**
 * Zakázané globální funkce, které třída volá (podle zdrojového souboru třídy).
 *
 * @param  class-string  $class
 * @return list<string>
 */
function forbiddenCallsIn(string $class): array
{
    $code = (string) file_get_contents((string) (new ReflectionClass($class))->getFileName());

    return array_values(array_intersect(PhpFiles::calledFunctions($code), templateForbiddenFunctions()));
}

/**
 * Nálezy bez „není final“: anonymní třída v testu kontroly final být nemůže, takže testy, že
 * kontrola umí selhat, se ptají jen na parametry konstruktoru.
 *
 * @param  list<string>  $violations
 * @return list<string>
 */
function parameterViolations(array $violations): array
{
    return array_values(array_filter($violations, fn (string $violation) => ! str_ends_with($violation, ' není final')));
}

/**
 * Třídy aplikace a testovací podpory odchozích zpráv, které dědí nebo implementují `$type`.
 *
 * @param  class-string  $type
 * @return list<class-string>
 */
function outboundClassesOf(string $type): array
{
    $classes = [...PhpFiles::classesUnder('app'), ...PhpFiles::classesUnder('tests/Support/Outbound')];

    return array_values(array_filter($classes, fn (string $class) => class_exists($class) && is_subclass_of($class, $type)));
}

arch('odchozí zprávu zákazníkovi skládá jen hranice CustomerOutbox')
    ->expect(OutboundMessage::class)
    ->toOnlyBeUsedIn([CustomerOutbox::class, OutboundMessages::class, OutboundQueue::class, 'Tests']);

// Obsah ze šablony vzniká jen v registru šablon, který ověří tvrzení (#215); hranice ho jen přebírá.
arch('šablonu zprávy vykreslí jen registr MessageTemplates')
    ->expect(RenderedTemplate::class)
    ->toOnlyBeUsedIn([MessageTemplates::class, CustomerOutbox::class, OutboundMessage::class, 'Tests']);

// Text modelu jde zákazníkovi jen po tvrzeních a kontrole (invariant §1.3): z `reply_customer` v rozhovoru (#623)
// a z `write_customer` z myšlení (#1281).
arch('text po kontrole skládají jen nástroje reply_customer a write_customer')
    ->expect(CheckedReply::class)
    ->toOnlyBeUsedIn([ReplyCustomerTool::class, WriteCustomerTool::class, ToolHandover::class, CustomerOutbox::class, OutboundMessage::class, OutboundMessages::class, 'Tests']);

// Schválenou odpověď skládá jen odložený příkaz, který před tím ověří tvrzení karty (#630).
arch('schválenou odpověď skládá jen příkaz customer_reply')
    ->expect(ApprovedReply::class)
    ->toOnlyBeUsedIn([CustomerReplyCommand::class, CustomerOutbox::class, OutboundMessage::class, OutboundMessages::class, 'Tests']);

// Název zakázky ve zprávě o nabídce je text schválený řemeslníkem (#2004): vzniká jen ze schválené karty, nebo z uložené
// zprávy o nabídce, která ho z ní už nesla (připomenutí, #56), a nese ho jen tvrzení nabídky. Jinde by šel do tvrzení
// text bez schválení.
arch('název zakázky schválený řemeslníkem používá jen zpráva o nabídce')
    ->expect(ApprovedJobTitle::class)
    ->toOnlyBeUsedIn([QuoteSentMessage::class, QuoteMessageClaim::class, 'Tests']);

// Název z náhledu karty (#2004) vzniká jen v náhledu, který nic neodesílá, a odeslání ho nepoužije.
arch('název zakázky z náhledu karty používá jen náhled karty nabídky')
    ->expect(ProposedJobTitle::class)
    ->toOnlyBeUsedIn([QuoteSentCardPreview::class, QuoteMessageClaim::class, 'Tests']);

arch('náhled karty nabídky nic neodesílá')
    ->expect(QuoteSentCardPreview::class)
    ->not->toUse([PortalMessages::class, OutboundMessages::class, CustomerOutbox::class]);

arch('zpráva o nabídce nepošle název z náhledu karty')
    ->expect(QuoteSentMessage::class)
    ->not->toUse(ProposedJobTitle::class);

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

/*
 * Modul šablony ani tvrzení si nic nevezmou ani mimo konstruktor (#215): kontejner, model, fasády,
 * databázi ani záznam s textem. Hodnoty jdou do šablony jen z tvrzení, která složil volající.
 */
/**
 * Traity, ze kterých třídy skládají text: jejich kód platí za kód šablony (review #2276 L2).
 *
 * @param  list<class-string>  $classes
 * @return list<class-string>
 */
function traitsOf(array $classes): array
{
    return array_values(array_unique(array_merge(...array_map(fn (string $class) => array_values(class_uses($class)), $classes))));
}

test('moduly šablon a tvrzení nesahají do kontejneru, na model ani do databáze', function () {
    $modules = [...outboundClassesOf(TemplateModule::class), ...outboundClassesOf(TemplateClaim::class)];
    $classes = [...$modules, ...traitsOf($modules)];

    expect($classes)->toContain(HandoffTemplate::class, VisitTime::class, OffersTwoSlots::class)
        ->and(templateForbidden())->toContain(RoomMessage::class)
        ->and(templateForbiddenFunctions())->toContain('app', 'resolve');
    expect($classes)->not->toUse(templateForbidden())
        ->and(array_merge(...array_map(forbiddenCallsIn(...), $classes)))->toBe([]);
});

arch('kontrola tříd umí selhat na třídě, která sahá na záznam')
    ->expect(ContainerReader::class)
    ->toUse([RoomMessage::class]);

test('kontrola funkcí umí selhat na třídě, která volá app()', function () {
    expect(forbiddenCallsIn(ContainerReader::class))->toBe(['app']);
});

test('čtení volaných funkcí pozná app a resolve v každém tvaru a nezaměňuje metody', function (string $code, array $expected) {
    expect(PhpFiles::calledFunctions('<?php '.$code))->toBe($expected);
})->with([
    'bez argumentu' => ['$x = app();', ['app']],
    's argumentem' => ['$x = app(Foo::class);', ['app']],
    's lomítkem' => ['$x = \\app();', ['app']],
    'resolve s lomítkem' => ['$x = \\resolve(Foo::class);', ['resolve']],
    'první třída callable' => ['$x = app(...);', ['app']],
    'v namespace' => ['namespace A; $x = app();', ['app']],
    'metoda ani statická metoda' => ['$a->app(); A::resolve(); $a?->app();', []],
    'deklarace a new' => ['function app() {} new resolve();', []],
    'komentář' => ['// app()', []],
]);

test('moduly šablon jsou final a nemají parametry konstruktoru', function () {
    $modules = outboundClassesOf(TemplateModule::class);

    expect($modules)->not->toBe([])
        ->and(array_merge(...array_map(fn (string $class) => moduleViolations(new ReflectionClass($class)), $modules)))->toBe([]);
});

test('tvrzení šablon jsou final a nesou jen čísla, ano/ne, výčty, časy, ID záznamů a jiná tvrzení', function () {
    $claims = outboundClassesOf(TemplateClaim::class);

    expect($claims)->not->toBe([])
        ->and(array_merge(...array_map(fn (string $class) => claimViolations(new ReflectionClass($class)), $claims)))->toBe([]);
});

test('test tvrzení umí selhat na tvrzení, které unese text', function (object $claim) {
    expect(parameterViolations(claimViolations(new ReflectionClass($claim))))->not->toBe([]);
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
    'pole' => [new readonly class(['Volný text'])
    {
        /** @param  list<string>  $lines */
        public function __construct(public array $lines) {}
    }],
    'třída s textem' => [new readonly class(new CheckedReply('Volný text'))
    {
        public function __construct(public CheckedReply $reply) {}
    }],
    'text ve vlastnosti mimo konstruktor' => [new readonly class(1)
    {
        public string $text;

        public function __construct(public int $count) {}
    }],
    'vlastnost bez typu' => [new class(1)
    {
        public $text;

        public function __construct(public int $count) {}
    }],
]);

test('test tvrzení nechá projít povolené hodnoty', function () {
    $claim = new readonly class(1, 1.5, true, InitiatedBy::Reply, null, new VisitTime(CarbonImmutable::now()), Uuid::uuid7())
    {
        public function __construct(public int $count, public float $ratio, public bool $paid, public InitiatedBy $origin, public ?CarbonImmutable $at, public VisitTime $visit, public UuidInterface $id) {}
    };

    expect(parameterViolations(claimViolations(new ReflectionClass($claim))))->toBe([]);
});

test('test modulů umí selhat na modulu, který si něco bere z kontejneru', function () {
    $module = new readonly class(new VisitTime(CarbonImmutable::now()))
    {
        public function __construct(public VisitTime $dependency) {}
    };

    expect(parameterViolations(moduleViolations(new ReflectionClass($module))))->not->toBe([]);
});
