<?php

namespace App\Domain\Ai\Canonical;

use App\Domain\Ai\Block;
use App\Domain\Ai\Effort;
use App\Domain\Ai\Internal\Canonical\PromptFields;
use App\Domain\Ai\Internal\Canonical\UsageFields;
use App\Domain\Ai\Internal\JsonFields;
use App\Domain\Ai\Internal\JsonObject;
use App\Domain\Ai\Message;
use App\Domain\Ai\OpaqueBlock;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Role;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolUse;
use InvalidArgumentException;
use stdClass;

/**
 * Kanonický formát portu: jediná serializace doménových typů. Slouží záznamu volání
 * (`model_calls.request` a `response`), obnově tahu i exportu do eval sady; tvar providera
 * v něm je jen obsah {@see OpaqueBlock}.
 *
 * Request i response nesou `format_version`. Kodek čte verze z {@see self::readableVersions()},
 * jinou nepřečte ({@see UnsupportedFormatVersion}); co s takovým záznamem, rozhoduje čtenář.
 *
 * Změna invariantu = nová `format_version`. Když doménový typ začne odmítat něco, co dřív přijal
 * (nový povinný klíč, užší povolené hodnoty, jiná pravidla bloků ve zprávě), starý záznam by se
 * přečíst nepovedl; proto se zvedne verze, ne jen upraví kontrola.
 * Odmítnutý vstup nástroje přidává tvar input: null, který rozšiřuje verzi 3 a staré záznamy dál platí.
 */
final class Codec
{
    /**
     * 2: request nese `strict` nástrojů, `output_schema`, `effort`, `thinking`, `parallel_calls` a `stable_prefix` (#103).
     * 3: zápis do cache podle životnosti a segment prefixu s životností (#135).
     * 4: zápis do cache pojmenovaný podle `CacheLifetime`, ne podle providera (#754).
     * Request ve verzi 4 nese i `tool_usage` (#1068); bez klíče platí `auto`, verze se proto nemění.
     * Stejně `mode` (režim tahu pro rozpad útraty, #1135): bez klíče je `null`, obnovený tah ho zachová.
     */
    public const int FORMAT_VERSION = 4;

    /** Účel tahu v requestech z doby před přejmenováním (#758); v logu dožijí nejvýš retencí. */
    private const string STORED_TURN_PURPOSE = 'tah';

    /**
     * Prompt nebo odpověď jako kanonický JSON.
     */
    public static function toCanonical(Prompt|Reply $value): string
    {
        return JsonObject::encode($value instanceof Prompt ? self::request($value) : self::response($value));
    }

    /**
     * @throws UnsupportedFormatVersion když je záznam v jiné verzi formátu
     * @throws InvalidArgumentException když záznam nemá kanonický tvar
     */
    public static function promptFromCanonical(string $json): Prompt
    {
        $request = self::open($json);

        return new Prompt(
            JsonFields::string($request, 'system'),
            array_map(fn (stdClass $message) => new Message(
                Role::tryFrom(JsonFields::string($message, 'role')) ?? throw new InvalidArgumentException('Neznámá role zprávy.'),
                self::blocks($message),
            ), JsonFields::objects($request, 'messages')),
            self::purpose(JsonFields::string($request, 'purpose')),
            ...PromptFields::canonical()->read($request),
            mode: JsonFields::optionalString($request, 'mode'),
            annotations: JsonFields::optionalObject($request, 'annotations'),
        );
    }

    /**
     * Pole `Promptu` vedle systému a zpráv (nástroje, schéma odpovědi, úsilí, přemýšlení,
     * paralelní volání, stabilní prefix) z ručního zápisu v kanonickém tvaru, tedy z eval
     * případu: chybějící klíč nechá výchozí hodnotu `Promptu`. Vrací pojmenované argumenty
     * konstruktoru `Prompt`.
     *
     * @return array{tools?: list<Tool>, maxTokens?: ?int, outputSchema?: ?OutputSchema, effort?: ?Effort, thinking?: Thinking, parallelToolCalls?: bool, stablePrefix?: list<PrefixSegment>, toolUse?: ToolUse}
     *
     * @throws InvalidArgumentException když pole má špatný tvar
     */
    public static function promptOptions(stdClass $draft): array
    {
        return PromptFields::withDefaults()->read($draft);
    }

    /**
     * Klíče, které {@see self::promptOptions()} čte (eval případ je smí mít vedle systému a zpráv).
     *
     * @return list<string>
     */
    public static function promptKeys(): array
    {
        return PromptFields::withDefaults()->keys();
    }

    /**
     * @throws UnsupportedFormatVersion když je záznam v jiné verzi formátu
     * @throws InvalidArgumentException když záznam nemá kanonický tvar
     */
    public static function replyFromCanonical(string $json): Reply
    {
        $response = self::open($json);
        $usage = JsonFields::object($response, 'usage');
        $content = self::blocks($response);

        foreach ($content as $block) {
            if (! in_array($block::class, Message::ALLOWED[Role::Assistant->value], true)) {
                throw new InvalidArgumentException(sprintf('Blok `%s` v odpovědi modelu být nemůže.', $block::kind()));
            }
        }

        /** @var list<Text|ToolCall|OpaqueBlock> $content */
        return new Reply(
            $content,
            StopReason::tryFrom(JsonFields::string($response, 'stop_reason')) ?? throw new InvalidArgumentException('Neznámý důvod zastavení.'),
            UsageFields::read($usage, JsonFields::int($response, 'format_version')),
        );
    }

    /**
     * Verze, které kodek přečte; jediný seznam je tabulka klíčů spotřeby ({@see UsageFields}).
     * Verze 3 se od 4 liší jen jmény zápisu do cache; záznamy dožijí retencí `model_calls`
     * a tahy se z nich obnovují.
     *
     * @return list<int>
     */
    public static function readableVersions(): array
    {
        return UsageFields::versions();
    }

    /** Obnovený tah pokračuje se současným účelem, jinak by nezapsané volání tah nezastavilo ({@see Prompt::PURPOSE_TURN}). */
    private static function purpose(string $stored): string
    {
        return $stored === self::STORED_TURN_PURPOSE ? Prompt::PURPOSE_TURN : $stored;
    }

    /**
     * @return array<string, mixed>
     */
    private static function request(Prompt $prompt): array
    {
        return [
            'format_version' => self::FORMAT_VERSION,
            'purpose' => $prompt->purpose,
            'mode' => $prompt->mode,
            ...($prompt->annotations === null ? [] : ['annotations' => $prompt->annotations]),
            'system' => $prompt->system,
            'messages' => array_map(fn (Message $message) => [
                'role' => $message->role->value,
                'content' => array_map(self::block(...), $message->content),
            ], $prompt->messages),
            'tools' => array_map(fn (Tool $tool) => [
                'name' => $tool->name,
                'description' => $tool->description,
                'parameters_schema' => JsonObject::decode($tool->parametersSchema, 'Schéma parametrů nástroje'),
                'strict' => $tool->strict,
            ], $prompt->tools),
            'max_tokens' => $prompt->maxTokens,
            'output_schema' => $prompt->outputSchema === null ? null : [
                'name' => $prompt->outputSchema->name,
                'schema' => JsonObject::decode($prompt->outputSchema->schema, 'Schéma odpovědi'),
            ],
            'effort' => $prompt->effort?->value,
            'thinking' => $prompt->thinking->value,
            'parallel_calls' => $prompt->parallelToolCalls,
            'stable_prefix' => array_map(fn (PrefixSegment $segment) => [
                'text' => $segment->text,
                'lifetime' => $segment->lifetime->value,
            ], $prompt->stablePrefix),
            'tool_usage' => $prompt->toolUse->value,
        ];
    }

    /**
     * Kanonická data odpovědi pro serializaci a kontrolu před uložením.
     *
     * @return array<string, mixed>
     */
    public static function response(Reply $reply): array
    {
        return [
            'format_version' => self::FORMAT_VERSION,
            'content' => array_map(self::block(...), $reply->content),
            'stop_reason' => $reply->stopReason->value,
            'usage' => UsageFields::write($reply->usage, self::FORMAT_VERSION),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function block(Block $block): array
    {
        return ['kind' => $block::kind(), ...$block->toCanonical()];
    }

    /**
     * @return list<Block>
     */
    private static function blocks(stdClass $owner): array
    {
        $kinds = [];
        foreach (array_merge(...array_values(Message::ALLOWED)) as $class) {
            $kinds[$class::kind()] = $class;
        }

        return array_map(function (stdClass $block) use ($kinds): Block {
            $kind = JsonFields::string($block, 'kind');
            $class = $kinds[$kind] ?? throw new InvalidArgumentException("Neznámý druh bloku `{$kind}`.");

            return $class::fromCanonical($block);
        }, JsonFields::objects($owner, 'content'));
    }

    private static function open(string $json): stdClass
    {
        $value = JsonObject::decode($json, 'Kanonický záznam');
        $version = $value->format_version ?? null;

        return in_array($version, self::readableVersions(), true) ? $value : throw UnsupportedFormatVersion::found($version);
    }
}
