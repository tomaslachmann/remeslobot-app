<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Records\Quotes\QuotesRecordKind;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Detail nabídky ze šuplíku pro aplikaci (#1535), jak ho přečetl druh záznamu ({@see QuotesRecordKind::read()}):
 * hlavička verze, kterou zákazník vidí, všechny verze s částkou v haléřích a příběh nabídky. Báře jdou částky ve tvaru
 * k vyslovení, sem se bere jen to, co aplikace kreslí. Co je jen pro aplikaci, je v bloku `app` verze.
 *
 * @property array{address: string, state: string, lapsed: bool, job: string, job_title: string, customer: string|null, customer_name: string|null, revision_no: int, sent_at: string|null, has_unsent_changes: bool, accepted_at: string|null, decline_customer_words: string|null, valid_until: string|null, revisions: list<array{revision_no: int, sent_at: string|null, accepted: bool, app: array{payable_hellers: int|null, currency: string, pdf_revision_id: string|null}}>, story: list<array{kind: string, at: string, revision_no: int|null, by: string}>} $resource
 */
final class DrawerQuoteResource extends JsonResource
{
    public static $wrap = null;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $quote = $this->resource;

        // Tvar pole bere kontrakt z inline `@var`: čtení druhu je pro něj jen pole bez typů.
        return [
            /** @var string */
            'address' => $quote['address'],
            /** @var string `draft`, `sent`, `accepted`, `declined`, `expired` nebo `withdrawn` */
            'state' => $quote['state'],
            /** @var bool odeslané nabídce uplynula platnost (uložený stav se tím nemění) */
            'lapsed' => $quote['lapsed'],
            /** @var string */
            'job' => $quote['job'],
            /** @var string */
            'job_title' => $quote['job_title'],
            /** @var string|null */
            'customer' => $quote['customer'],
            /** @var string|null */
            'customer_name' => $quote['customer_name'],
            /** @var int číslo verze, kterou zákazník vidí (poslední odeslaná, jinak koncept) */
            'revision_no' => $quote['revision_no'],
            /** @var string|null čas odeslání zobrazené verze (ISO 8601 v pásmu firmy) */
            'sent_at' => $quote['sent_at'],
            /** @var bool nad zobrazenou verzí leží neodeslaná úprava */
            'has_unsent_changes' => $quote['has_unsent_changes'],
            /** @var string|null čas přijetí (ISO 8601 v pásmu firmy) */
            'accepted_at' => $quote['accepted_at'],
            /** @var string|null slova zákazníka u odmítnutí, ne fakt */
            'decline_customer_words' => $quote['decline_customer_words'],
            /** @var string|null poslední den platnosti */
            'valid_until' => $quote['valid_until'],
            /** @var list<array{revision_no: int, sent_at: string|null, accepted: bool, payable_hellers: int|null, currency: string, pdf_revision_id: string|null}> verze od první: číslo, částka k úhradě v haléřích, odesláno (`null` u konceptu), přijata zákazníkem, ID verze pro stažení PDF (`null`, dokud PDF není) */
            'revisions' => array_map(fn (array $revision) => [
                'revision_no' => $revision['revision_no'],
                'sent_at' => $revision['sent_at'],
                'accepted' => $revision['accepted'],
                'payable_hellers' => $revision['app']['payable_hellers'],
                'currency' => $revision['app']['currency'],
                'pdf_revision_id' => $revision['app']['pdf_revision_id'],
            ], $quote['revisions']),
            /** @var list<array{kind: 'created'|'edited'|'sent'|'accepted'|'declined'|'withdrawn', at: string, revision_no: int|null, by: 'customer'|'tradesman'|'system'}> příběh od nejstaršího kroku, `by` říká, kdo krok provedl (odmítnutí zákazníkem × řemeslníkem při ztrátě zakázky); druhů může přibýt, neznámý mobil přeskočí */
            'story' => $quote['story'],
        ];
    }
}
