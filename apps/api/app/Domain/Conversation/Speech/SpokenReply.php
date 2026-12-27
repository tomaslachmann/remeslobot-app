<?php

namespace App\Domain\Conversation\Speech;

use App\Domain\Company\Persona\CompanyAssistant;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\SpendingCap\ReducedMode\ReducedModeInEffect;
use Illuminate\Support\Facades\Config;

/**
 * Co se z rozhovoru smí přečíst nahlas a jakým hlasem (#2446); jediné místo pravidla. Čte se jen text, který napsal
 * parťák; co v záznamu je a kdo ho psal, říká modul druhu. Karta, blok ani vymazaný záznam text nemají. Hlas patří dvojici
 * firmy, ne jménu: parťák s vlastním jménem mluví dál. Text nese značky tučného a seznamů, odstraní je společná
 * `heardSentence` z kontraktu, stejně jako pro čtečku obrazovky.
 */
final readonly class SpokenReply
{
    /** Kód odmítnutí čtení v úsporném režimu, stejný pro všechny důvody; důvod říká věta. */
    public const string REDUCED_MODE = 'read_aloud_reduced_mode';

    private function __construct(public string $text, public string $voice, public string $language) {}

    /** `null`, když se záznam nečte nebo dvojice firmy hlas nemá. Volá se v kontextu firmy záznamu. */
    public static function of(ConversationEntry $entry): ?self
    {
        $text = self::textOf($entry);
        $voice = $text === null ? null : self::voiceOf($entry->company_id);

        return $text === null || $voice === null ? null : new self($text, $voice, Config::string('speech.language'));
    }

    /** Text, který se ze záznamu čte; `null`, když se nečte. */
    public static function textOf(ConversationEntry $entry): ?string
    {
        $kind = app(EntryKinds::class)->stored($entry->kind);
        $text = $kind->author() === EntryAuthor::Assistant ? $kind->view($entry)->text : null;

        return $text === null || trim($text) === '' ? null : $text;
    }

    /** Hlas parťáka firmy, pro všechny její záznamy stejný; `null`, když ho nemá. */
    public static function voiceOf(string $companyId): ?string
    {
        return CompanyAssistant::of($companyId)->providerVoice;
    }

    /**
     * Proč firma teď nečte nahlas; `null`, když číst smí. Čtení je placené volání, v úsporném režimu se proto nečte,
     * ať je důvod jakýkoli ({@see ReducedModeInEffect}, #2471, #2475). Totéž ukáže tlačítko v aplikaci i odmítnutí.
     */
    public static function blockedFor(string $companyId): ?string
    {
        return app(ReducedModeInEffect::class)->reason($companyId)?->explanation();
    }
}
