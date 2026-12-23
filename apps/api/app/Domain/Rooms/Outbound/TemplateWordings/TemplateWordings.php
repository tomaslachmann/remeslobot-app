<?php

namespace App\Domain\Rooms\Outbound\TemplateWordings;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\People\Names\NameForms;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Support\Tenancy\CompanyContext;

/**
 * Znění šablon schválená firmou (#56): jediné místo, kde se text šablony skládá ze znění a hodnot z tvrzení. Šablona,
 * která znění firmy připouští, dává vzor se zástupnými místy ({@see MessageTemplate::pattern()}); firma ho smí nahradit
 * vlastním, které model převedl jednou a řemeslník schválil. Za běhu se do znění jen dosazují hodnoty: model do něj
 * nezasahuje a kód ho nečte jako jazyk (ADR 0041). Hlídá se jen stavba: stejná zástupná místa ve stejném pořadí, každé
 * jednou, takže zpráva dál nese jen hodnoty z tvrzení. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class TemplateWordings
{
    /** Zpráva ze šablony je krátká; delší znění je chyba modelu, ne tón. */
    public const int MAX_LENGTH = 600;

    /** Text šablony: schválené znění firmy, jinak výchozí vzor; šablona bez vzoru svůj text z kódu. */
    public function text(MessageTemplate $template, TemplateClaims $claims, AssistantPersona $persona): string
    {
        $pattern = $template->pattern();
        if ($pattern === null) {
            return $template->text($claims, $persona);
        }

        return MessageTemplate::fill($this->approved($template->name()) ?? $pattern, $template->slots($claims, $persona));
    }

    /** Znění šablony `$template`, které firma schválila, nebo `null` (platí výchozí). */
    public function approved(string $template): ?string
    {
        // Mimo kontext firmy by čtení tiše vrátilo výchozí znění (fail-closed): radši chyba než jiný text, než řemeslník schválil.
        CompanyContext::active();
        $text = TemplateWording::query()->where('template', $template)->value('text');

        return is_string($text) ? $text : null;
    }

    /**
     * Jde `$text` uložit jako znění šablony? Šablona znění firmy připouští, text je v mezích a nese přesně zástupná
     * místa výchozího vzoru ve stejném pořadí.
     *
     * @throws Rejection `wording_not_supported`, `invalid_wording`
     */
    public function check(MessageTemplate $template, string $text): void
    {
        $pattern = $template->pattern() ?? throw new Rejection('wording_not_supported', 'Tahle šablona vlastní znění firmy nemá.');
        if (! NameForms::storable($text) || mb_strlen($text) > self::MAX_LENGTH) {
            throw new Rejection('invalid_wording', 'Znění musí být krátký text bez řídicích znaků.');
        }
        if (self::slots($text) !== self::slots($pattern)) {
            throw new Rejection('invalid_wording', 'Znění musí nést stejná zástupná místa jako výchozí, každé jednou a ve stejném pořadí: '.implode(' ', self::slots($pattern)).'.');
        }
    }

    /**
     * Zástupná místa v textu, jak jdou za sebou (`{quote}`); osamělá složená závorka se počítá taky, ať ve znění nezůstane.
     * Výraz čte jen strukturovaná zástupná místa, ne češtinu (ADR 0041).
     *
     * @return list<string>
     */
    private static function slots(string $text): array
    {
        preg_match_all('/\{[a-z_]*\}|[{}]/', $text, $found);

        return $found[0];
    }
}
