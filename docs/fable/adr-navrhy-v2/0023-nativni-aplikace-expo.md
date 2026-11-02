---
status: proposed, upřesněno ADR 0043
supersedes: 0012
---

# Aplikace řemeslníka je nativní (Expo), web zůstává pro portál a profil

Aplikace pro řemeslníka a jeho členy je nativní iOS a Android aplikace z jednoho TypeScript kódu v **Expo SDK 58** (React Native 0.88, React 19.3; ověřeno 30. 10. 2026 na docs.expo.dev). Moduly: `expo-audio` (záznam), `expo-camera`, `expo-sqlite` (jen cache ke čtení; offline fronta není, ADR 0043), `expo-notifications` (tokeny APNs/FCM; doručení přímo z Laravelu, ne přes Expo Push Service), `expo-background-task`, `expo-share-intent` 9.x (share extension na iOS, intent na Androidu; komunitní balíček s podporou SDK 58), `expo-secure-store`. Build a podepisování přes EAS Build (TestFlight a interní Play test od fáze 0), JS opravy přes EAS Update, nativní release každé 2–4 týdny přes review.

Důvod je produkt, ne móda: hlavní vstup je záznam, a na iOS v PWA chybí Web Share Target (sdílení SMS nebo WhatsApp zprávy do aplikace), mikrofon je spolehlivý jen v otevřené kartě Safari, push jen u aplikace přidané na plochu a úložiště iOS maže. Nativní aplikace navíc přináší důvěru „je to v App Storu“, kterou česká konkurence většinou nemá.

Web zůstává v Blade s malým množstvím TypeScriptu: portál zákazníka (`/p/<token>`), veřejný profil s poptávkovým formulářem (iframe loader < 15 kB), e-maily, stránky předplatného a export dat. React SPA, PWA a Workbox z ADR 0012 odpadají; kontrakt OpenAPI → `openapi-typescript` + `openapi-fetch` v `packages/api-client` zůstává a používá ho aplikace v Expu. Push: APNs a FCM z Laravelu, payload jen `{type, card_id}`, obsah se načte po otevření.

## Considered Options

- PWA (ADR 0012, Q22): zamítnuto z důvodů výše; zůstává jen pro portál a profil, které sdílení ani mikrofon nepotřebují.
- Capacitor (obal React SPA): nejrychlejší cesta k ikoně v App Storu, ale UI je WKWebView, share extension vyžaduje vlastní nativní kód a nahrávání jde přes web API. Řeší distribuci, ne zážitek.
- Swift + Kotlin: nejlepší pocit, dva kódy a dva jazyky pro jednoho vývojáře.
- Expo Push Service místo přímého APNs/FCM: méně práce, další zpracovatel bez přínosu.

## Consequences

- Mění Q22, Q31 (push), Q33 (viz ADR 0024), ADR 0017, ADR 0020 (viz ADR 0025) a předplatné (viz ADR 0029).
- Fixní náklady: Apple Developer Program 99 USD/rok (ověřeno), Google Play 25 USD jednorázově (neověřeno), EAS Free nebo Starter 19 USD/měs.
- Testy klienta: Jest + React Native Testing Library, Maestro na 6 klíčových toků místo Playwrightu; agenti mohou ověřovat obrazovky v iOS simulátoru.
- API se verzuje se zpětnou kompatibilitou pro 2 verze aplikace (`oasdiff` v CI), protože klient se neaktualizuje okamžitě.
- `packages/ui` (shadcn) odpadá; doménové komponenty žijí v `apps/mobile/features`.
- Kancelářská persona bez nativní aplikace: po MVP Expo web build nebo Blade admin.
- Podmínka: spike S3 (mikrofon, share intent na iOS i Androidu, push, EAS build) musí projít do 5 dnů práce; jinak se forma přehodnotí.
