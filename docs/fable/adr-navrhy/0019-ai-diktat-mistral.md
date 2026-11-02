---
status: superseded by ADR 0042 a přepsaným návrhem 0026
---

# Diktát přes Mistral (Voxtral + structured output) s ElevenLabs jako zálohou

Diktát (Q24) má dva kroky: přepis řeči na text a převod textu na návrh vstupu akce `CreateQuoteDraft`/`CreateJob` (JSON schema generované z DTO, ADR 0013). Oba kroky jdou přes `laravel/ai` 1.x, který podporuje přepis i structured output a mezi providery přepíná konfigurací.

Primární poskytovatel: **Mistral**. Data jsou standardně hostovaná v EU, jedna zpracovatelská smlouva pokryje přepis (`voxtral-mini-transcribe-3`, 0,0035 $/min) i LLM (`response_format: json_schema`). Minuta diktátu tak stojí řádově desetiny koruny.

Podmínka: čeština u Voxtral 3 není v dokumentaci výslovně uvedená (jen v benchmarku v oznámení). Proto spike na začátku fáze 7: 30 nahrávek z reálného prostředí (venku, v autě, s hlukem) proti Mistral a **ElevenLabs Scribe v2** (čeština výslovně „Excellent“, 0,22 $/h, EU rezidence jen v Enterprise, jinak SCC). Vyhraje nižší chybovost na číslech a jednotkách („dvanáct metrů čtverečních“, „1 200 korun“).

Pravidla: audio se po přepisu maže (ponechá se jen text), log `dictations` ukládá text, návrh a to, co uživatel nakonec potvrdil (měření kvality). Měsíční limit minut na firmu. Diktát nemá nástroje ani přístup k datům firmy kromě seznamu uložených položek a jmen zákazníků pro párování.

## Considered Options

- OpenAI (`gpt-4o-mini-transcribe` + GPT): EU rezidence jen po schválení a dodatku o retenci; jinak SCC. Zamítnuto jako primární kvůli složitější EU cestě, zůstává jako třetí kandidát.
- Claude přes AWS Bedrock (EU cross-region): kvalitní extrakce, ale přepis řeči je jinde, takže dva zpracovatelé. Kandidát pro plného asistenta po MVP.
- Přepis v prohlížeči (Web Speech API): zamítnuto, kvalita a dostupnost na iOS/Androidu se liší a Q24 chce přepis na serveru.

## Consequences

- Volba poskytovatele je konfigurace, ne kód; spike rozhodne bez přepisování.
- Starý stack (OpenAI Agents SDK worker, ElevenLabs realtime proxy) se nepřebírá.
