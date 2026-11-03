<?php

namespace App\Http\Resources;

use App\Domain\Users\LegalDocuments\RegistrationScreenTexts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Sekce obrazovky registrace (#179). Políčka jsou v pořadí `consents` z `GET /legal-documents`
 * a každé nese jméno souhlasu, ke kterému patří.
 *
 * @property RegistrationScreenTexts $resource
 */
final class RegistrationScreenTextsResource extends JsonResource
{
    /** Bez obalu `data`, stejně jako ostatní odpovědi API. */
    public static $wrap = null;

    /** @return array{title: string, explanation: string, consents: list<array{name: string, label: string}>, note: string, submit: string} */
    public function toArray(Request $request): array
    {
        $labels = $this->resource->consentLabels;

        return [
            /** Nadpis obrazovky. */
            'title' => $this->resource->title,
            /** Vysvětlení pod nadpisem. */
            'explanation' => $this->resource->explanation,
            /**
             * Popisek nezaškrtnutého políčka každého povinného souhlasu; `name` je jméno souhlasu z `consents`.
             *
             * @var list<array{name: string, label: string}>
             */
            'consents' => array_map(fn (string $name, string $label) => ['name' => $name, 'label' => $label], array_keys($labels), $labels),
            /** Informace pod políčky. */
            'note' => $this->resource->note,
            /** Text tlačítka. */
            'submit' => $this->resource->submit,
        ];
    }
}
