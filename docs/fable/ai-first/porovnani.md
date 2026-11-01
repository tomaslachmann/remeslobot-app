# Porovnání AI-first návrhů

*30. 10. 2026. Srovnává sedm návrhů v této složce. Postoje uživatele jsou v `postoje-uzivatele.md`.*

| Návrh | Soubor | Typ | Jedna věta |
|---|---|---|---|
| A | `a-hlas-a-karta.md` | produkt | Řekni, vyfoť nebo přepošli a dostaneš kartu, kterou potvrdíš jedním ťuknutím. Bez chatu. AI netvoří ani koncepty, jen návrh karty. |
| B | `b-proaktivni-pilot.md` | produkt | Fronta „Co dál“ z pravidel nad událostmi. LLM jen píše texty. Automaticky vznikají jen koncepty. |
| C | `c-kanaly-remeslnika.md` | produkt | WhatsApp jako hlavní vstup řemeslníka, PWA jen „Dnes“ a „Ke kontrole“. **Uživatel: jen integrace, ne hlavní produkt.** |
| Otevřený | `otevreny-navrh.md` | produkt + technika | Asistent bez formulářů: záznam → návrh → klepnutí a hlídač z pravidel. Nativní Expo, onboarding z fotky faktury. |
| T1 | `t1-agent-v-laravelu.md` | technika | Agent v Laravel procesu (`laravel/ai`), streaming karty přes SSE, karta jako pozastavené volání nástroje. |
| T2 | `t2-samostatny-ai-runtime.md` | technika | Node runtime (Vercel AI SDK) vedle Laravelu. **Sám dochází k tomu, že se to nevyplatí**, Node nejvýš jako hlasová brána. |
| T3 | `t3-mcp-first.md` | technika | Jeden registr nástrojů ve tvaru MCP, vlastní asistent volá nástroje přímo v procesu, veřejný MCP endpoint až po MVP. |

## Na čem se shodují (6–7 ze 7)

1. **AI nejde odložit.** Odložit jde jen offline fronta (a hlas nebo veřejný MCP). Přijaté N4 v podobě „fáze 7 je oddělitelná“ tím padá a je potřeba ho znovu rozhodnout.
2. **Žádný chat jako hlavní rozhraní.** Vstup je záznam a výstup je karta nebo návrh k potvrzení. Otevřený návrh to formuluje jako „asistent je rozhraní, doména je paměť, akce jsou ruce“.
3. **Proaktivitu dělají pravidla, ne LLM** (B, otevřený, T1/T3 přes `job_events`). Je to levné, předvídatelné a testovatelné.
4. **Backend se nemění:** Laravel 13, Postgres s RLS, doménové akce a registr nástrojů z nich. Samostatná Node služba nestojí za to, a to podle T2 samotného.
5. **Náklady na AI jsou zanedbatelné:** odhady 3–63 Kč na firmu měsíčně, typicky 5–17 Kč. Většinu tvoří přepis řeči.
6. **Anthropic přímo nenabízí zpracování v EU.** Claude jen přes AWS Bedrock (Frankfurt, +10 %) nebo Google Vertex EU.
7. **ElevenLabs jako záloha nevyhovuje,** protože EU rezidenci má jen v Enterprise. Místo ní Deepgram EU.

## Kde se liší, rozhodne uživatel nebo spike

| Otázka | Varianty | Jak rozhodnout |
|---|---|---|
| Forma klienta | PWA (A, B, C, T1–T3) / **nativní Expo** (otevřený, uživatel) | Uživatel už chce nativní, ostatní s tím nepočítali. Mění to ADR 0012, 0017 (Apple kvůli App Store 4.8, pokud zůstane Google) a 0020 a předplatné (pravidla App Store 3.1.1/3.1.3). |
| Co smí AI zapsat | nic, jen návrh karty (A, T3, otevřený) / koncept (B) / pozastavené volání nástroje (T1) | Doporučuji „jen návrh“: nejjednodušší ADR 0007, žádné osiřelé koncepty. |
| Hlavní LLM | Mistral (T1, T3, otevřený) / Claude Haiku 5.5 přes Bedrock EU (A, B, C, T2) | Eval sada na 30–50 reálných záznamech, rozhodne kvalita a cena. |
| Streaming karty | ano (T1, T2) / ne, hotová karta do 4 s (T3) | Měření doby přepisu a odpovědi LLM na reálném diktátu. |
| Hlas v reálném čase | Node brána (T2) / jen nahrávka a dávkový přepis (ostatní) | Jen pokud dávkový přepis překročí 3 s. |
| Kanály (WhatsApp, e-mail) | součást MVP (C, A má e-mail) / po MVP | Uživatel: integrace, ne jádro. Doporučuji po MVP. |

## Ověřeno navíc

- Čeština u Voxtral 3: T2 tvrdí, že je doložená v oznámení. Moje kontrola 30. 10. ji v textu oznámení nenašla (stránka se renderuje skriptem). Čeština (`cs`) na stránce jazyků v dokumentaci Mistralu je v tabulce pro hlasy syntézy řeči, ne pro přepis. **Pro přepis tedy dál neověřeno**, rozhodne spike.

## Doporučená skladba

- **Směr a forma:** otevřený návrh. Asistent jako rozhraní nad doménou, nativní Expo, onboarding z fotky faktury.
- **Interakce:** karty z A (oprava hlasem na kartě, štítky nejistoty, tlačítko s názvem akce a částkou).
- **Proaktivita:** hlídač a fronta z B (pravidla, učení přijmout/zahodit, pravidlo se samo vypne).
- **Technika:** T3 + T1. Registr nástrojů ve tvaru MCP od fáze 0, volání přímo v procesu přes `laravel/ai`, veřejný MCP endpoint po MVP.
- **Kanály:** z C až po MVP, jako integrace.
- **Node služba:** nestavět, dokud ji neodůvodní měření (T2).

## První spiky (společné pro všechny)

1. **Čeština a čísla:** 30 nahrávek z terénu (Voxtral batch, Voxtral realtime, Deepgram), měřit chybovost na číslech a jednotkách a čas do textu.
2. **Wizard of Oz** se 3 řemeslníky. Karty a frontu „Co dál“ nahradí člověk, ještě před fází 2 (B).
3. **Eval LLM:** stejné záznamy → návrh, Mistral Small/Medium vs. Claude Haiku 5.5 na Bedrocku ve Frankfurtu. Ověřit dostupnost a cenu na účtu.
4. **Expo:** mikrofon, sdílení z WhatsAppu a SMS do aplikace, push na iOS a Androidu.
