---
status: superseded by ADR 0035
---

# Aplikace je React SPA (PWA), kontrakt je OpenAPI generované z Laravelu

Aplikace pro řemeslníka a portál zákazníka jsou jedna Vite + React 19 SPA s oddělenými route skupinami a layouty (portál je lazy chunk bez kódu aplikace). Data přes TanStack Query, routing React Router, UI shadcn nad `@base-ui/react` (jediná knihovna primitiv) a Tailwind 4. PWA přes `vite-plugin-pwa` (Workbox).

Kontrakt: Scramble vygeneruje `openapi.json` z FormRequestů a API Resources, `openapi-typescript` z něj udělá typy a `openapi-fetch` tenký klient v `packages/api-client`. Spec i klient jsou commitované a CI selže, když po regeneraci vznikne diff. Ruční přetypování odpovědí (staré `*Raw()` ×94) je zakázané lintem.

Veřejný profil (`remeslobot.cz/<firma>`) je server-side Blade (SEO, rychlost, bez JS) a poptávkový formulář je malý samostatný bundle (vanilla + iframe, cíl < 15 kB loader), který staví na dnešním `remeslobot-widget.js` (Shadow DOM, kontrola `origin`).

## Considered Options

- Inertia v3: méně kódu (žádné API pro vlastní UI), ale každý přechod je round-trip na server, takže offline režim v terénu (Q22) nejde. API stejně potřebujeme pro formulář, portál a AI.
- Livewire: offline prakticky nemožný.
- Spec-first (ruční OpenAPI YAML jako dnes): zamítnuto, dvě pravdy; u Laravelu je zdroj pravdy kód. Riziko Scramble 0.x zmírňuje commitovaná spec: kdyby Scramble selhal, spec se dál udržuje ručně.

## Consequences

- Validace žije na serveru; klient mapuje 422 chyby na pole formuláře. Zod jen pro offline frontu a čistě klientské formuláře.
- SPA je na `app.remeslobot.cz` a API na stejném originu (`/api`), takže Sanctum cookie auth funguje bez CORS.
