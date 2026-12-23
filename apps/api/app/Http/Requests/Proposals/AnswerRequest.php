<?php

namespace App\Http\Requests\Proposals;

use App\Domain\Proposals\DeviceSignature;
use App\Http\OpenApi\Json\JsonObject;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Odpověď řemeslníka na návrh: jedna z voleb, které návrh nabízí ve výpisu (`answer_options`),
 * nebo odpověď vlastními slovy v poli `free_text_field`. Co je platná odpověď, rozhodne druh
 * návrhu (`invalid_answer`). Souhlas s návrhem, který vyžaduje podpis, nese otisk obsahu a podpis
 * zařízení; podepsanou zprávu popisuje `packages/contracts/signatures/proposal-answer.json`.
 */
final class AnswerRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            /**
             * Odpověď přesně v tvaru volby z výpisu, třeba `{"decision": "approve"}`.
             * Volba s `allow` (`{"decision": "approve", "allow": {"area": "appointments", "for": "customer"}}`) je „příště se
             * neptat“: kartu potvrdí a v téže transakci zapíše dohodu, že Bára v celé oblasti `area` jedná sama a dá vědět,
             * u zákazníka karty (`customer`), nebo u všech (`everyone`). Nabízí ji jen výpis (`answer_options`); jinak je
             * `allow_not_offered` a nezapíše se nic, ani odpověď.
             *
             * @var JsonObject
             */
            'answer' => ['required', 'array'],
            /** Otisk obsahu návrhu, který řemeslník viděl (SHA-256 kanonického JSON, malá hex). */
            'payload_hash' => ['required_with:signature', 'string', 'size:64'],
            /** Podpis zprávy klíčem zařízení (ECDSA P-256 se SHA-256, DER v base64). */
            'signature' => ['required_with:payload_hash', 'string', 'max:256'],
        ];
    }

    /** @return array<string, mixed> */
    public function answer(): array
    {
        /** @var array<string, mixed> */
        return $this->input('answer');
    }

    public function deviceSignature(): ?DeviceSignature
    {
        return $this->has('signature') ? new DeviceSignature($this->string('payload_hash')->value(), $this->string('signature')->value()) : null;
    }
}
