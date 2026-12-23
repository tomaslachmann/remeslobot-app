<?php

namespace App\Domain\Rooms\Outbound\TemplateWordings;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\People\Names\NameForms;
use App\Domain\Rooms\Outbound\Links\MessageLink;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Domain\Rules\Kinds\Tone\ToneRules;
use App\Support\Tenancy\CompanyContext;

/**
 * Znění šablon schválená firmou (#56): jediné místo, kde se text šablony skládá ze znění a hodnot z tvrzení. Šablona,
 * která znění firmy připouští, dává vzor se zástupnými místy ({@see MessageTemplate::pattern()}); firma ho smí nahradit
 * vlastním, které model převedl jednou a řemeslník schválil. Za běhu se do znění jen dosazují hodnoty: model do něj
 * nezasahuje a kód ho nečte jako jazyk (ADR 0041). Hlídá se jen stavba: stejná zástupná místa ve stejném pořadí, každé
 * jednou, a mimo ně žádná číslice, takže pevná částka, datum ani sleva číslem neprojde. Číslo nebo slib slovy kód
 * nepozná: za slova znění ručí souhlas řemeslníka, který ho viděl celé. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class TemplateWordings
{
    public function __construct(private MessageTemplates $templates, private MessageLinks $links, private ToneRules $tones) {}

    /** Zpráva ze šablony je krátká; delší znění je chyba modelu, ne tón. */
    public const int MAX_LENGTH = 600;

    /**
     * Text šablony pro člověka `$recipientId`: schválené znění firmy, jinak výchozí vzor; šablona bez vzoru svůj text
     * z kódu. Člověk s vlastní dohodou o tónu („Panu Novákovi vykám“) dostane výchozí vzor (zakladatel 23. 12. 2026:
     * „Výchozí znění šablony (Doporučeno)“): znění firmy je převod jejího tónu a kód tón dohody nečte.
     */
    public function text(MessageTemplate $template, TemplateClaims $claims, AssistantPersona $persona, ?string $recipientId = null): string
    {
        $pattern = $template->pattern();
        if ($pattern === null) {
            return $template->text($claims, $persona);
        }

        $approved = $this->approved($template);
        $wording = $approved === null || $this->tones->personal($recipientId) !== null ? $pattern : $approved;

        return MessageTemplate::fill($wording, $template->slots($claims, $persona));
    }

    /**
     * Znění šablony `$template`, které firma schválila, nebo `null` (platí výchozí). Schválené znění, jehož zástupná místa
     * po změně výchozího vzoru už nesedí, neplatí: zákazník by dostal holé `{jméno}`, nebo by mu údaj chyběl.
     */
    public function approved(MessageTemplate $template): ?string
    {
        // Mimo kontext firmy by čtení tiše vrátilo výchozí znění (fail-closed): radši chyba než jiný text, než řemeslník schválil.
        CompanyContext::active();
        $text = TemplateWording::query()->where('template', $template->name())->value('text');

        return is_string($text) && self::slots($text) === self::slots((string) $template->pattern()) ? $text : null;
    }

    /** Znění `$wording` šablony s ukázkovými hodnotami: tak ho vidí řemeslník na kartě, bez zástupných míst. */
    public function sample(MessageTemplate $template, string $wording): string
    {
        return MessageTemplate::fill($wording, $template->samples());
    }

    /**
     * Jde `$text` uložit jako znění šablony `$template`? Jediná kontrola pro kartu i akci: šablona existuje a znění
     * firmy připouští, text je v mezích, nese přesně zástupná místa výchozího vzoru ve stejném pořadí, žádnou číslici
     * (karta říká, že údaje jsou jen příklad) a text odkazu jen jako zástupné místo (doslovný by odeslání nesložilo). Prázdný text je návrat k výchozímu.
     *
     * @throws Rejection `unknown_template`, `wording_not_supported`, `invalid_wording`
     */
    public function check(string $template, string $text): MessageTemplate
    {
        $found = $this->templates->find($template) ?? throw new Rejection('unknown_template', 'Taková šablona není.');
        $pattern = $found->pattern() ?? throw new Rejection('wording_not_supported', 'Tahle šablona vlastní znění firmy nemá.');
        if ($text === '') {
            return $found;
        }
        if (mb_strlen($text) > self::MAX_LENGTH || ! NameForms::printable($text)) {
            throw new Rejection('invalid_wording', 'Znění smí mít nejvýš '.self::MAX_LENGTH.' znaků a žádné řídicí znaky.');
        }
        if (self::slots($text) !== self::slots($pattern)) {
            throw new Rejection('invalid_wording', 'Znění musí nést stejná zástupná místa jako výchozí, každé jednou a ve stejném pořadí: '.implode(' ', self::slots($pattern)).'.');
        }
        if (preg_match('/\p{N}/u', $text) !== 0) {
            throw new Rejection('invalid_wording', 'Ve znění nesmí být číslice: částky a data doplňuje kód za zástupná místa.');
        }
        if (array_any($this->links->all(), fn (MessageLink $link): bool => str_contains($text, $link->placeholder()))) {
            throw new Rejection('invalid_wording', 'Odkaz do znění nepiš slovy, nech za něj jen zástupné místo ve složených závorkách.');
        }

        return $found;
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
