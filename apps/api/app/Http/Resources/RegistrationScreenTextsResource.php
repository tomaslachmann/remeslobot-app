<?php

namespace App\Http\Resources;

use App\Domain\Users\LegalDocuments\RegistrationScreenTexts;
use App\Http\OpenApi\Names\Registries\ConsentName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Sekce obrazovky registrace (#179). Každá sekce je prostý text, ne Markdown: klient ji ukáže
 * tak, jak je, i se zalomením řádků. Políčka jsou v pořadí `consents` z `GET /legal-documents`
 * a každé nese jméno souhlasu, ke kterému patří.
 *
 * @property RegistrationScreenTexts $resource
 */
final class RegistrationScreenTextsResource extends JsonResource
{
    /** Bez obalu `data`, stejně jako ostatní odpovědi API. */
    public static $wrap = null;

    /**
     * `consents[].name` je v kontraktu výčet {@see ConsentName} z inline `@var` níž, PHPStan v něm vidí `string`.
     *
     * @return array{title: string, explanation: string, consents: list<array{name: string, label: string}>, note: string, submit: string}
     */
    public function toArray(Request $request): array
    {
        $labels = $this->resource->consentLabels;

        return [
            /** Nadpis obrazovky; prostý text, ne Markdown. */
            'title' => $this->resource->title,
            /** Vysvětlení pod nadpisem; prostý text, ne Markdown. */
            'explanation' => $this->resource->explanation,
            /**
             * Popisek nezaškrtnutého políčka každého povinného souhlasu; `name` je jméno souhlasu z `consents`, `label` prostý text, ne Markdown.
             *
             * @var list<array{name: ConsentName, label: string}>
             */
            'consents' => array_map(fn (string $name, string $label) => ['name' => $name, 'label' => $label], array_keys($labels), $labels),
            /** Informace pod políčky; prostý text, ne Markdown. */
            'note' => $this->resource->note,
            /** Text tlačítka; prostý text, ne Markdown. */
            'submit' => $this->resource->submit,
        ];
    }
}
