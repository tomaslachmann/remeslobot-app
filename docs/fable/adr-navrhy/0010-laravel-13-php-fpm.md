---
status: accepted (grilling 31. 10. 2026, Q4)
---

# Backend v Laravelu 13 na PHP 8.5 FPM za Caddy

Backend je jedna Laravel 13 aplikace (ověřeno 30. 10. 2026: v13.39.0, security do 17. 3. 2028, PHP 8.3–8.5) na PHP 8.5 (8.5.12 obsahuje opravy CVE-2026-109618/109619, security do 31. 12. 2029) v oficiálním image `php:8.5-fpm` s pinovaným digestem. Před ní je Caddy 2 (TLS, statické soubory SPA, `php_fastcgi`). Stejný image pouští web (FPM), frontu (`queue:work` s `--max-jobs`/`--max-time`) a scheduler. Žádný Octane ani FrankenPHP worker mode: perzistentní stav mezi requesty je u multi-tenant aplikace zbytečné riziko.

Rozhodující je množství infrastruktury, kterou nepíšeme: fronty, scheduler, mail, notifikace, storage, migrace, factories, Policies, Cashier (Stripe), Sanctum, Socialite a `laravel/ai` 1.x (structured output i přepis řeči s providery OpenAI, Mistral, ElevenLabs a dalšími). Agenti generují idiomatický Laravel nejspolehlivěji.

Konvence proti „magii“: doménový kód v `app/Domain/<Oblast>` (akce, modely, policy, události), fasády jen v adaptérech (HTTP, joby, notifikace), Larastan na nejvyšší úrovni, Pest 5 + architektonické testy.

## Considered Options

- TypeScript full-stack (Node, Hono/Fastify, Drizzle, BullMQ, Better Auth): vážná alternativa. Jeden jazyk v monorepu, sdílená Zod schémata bez generování klienta a stará ISDOC/SPD logika je v TS. Zamítnuto, protože billing, fronty, mail, notifikace, auth, Policies a scheduler bychom skládali z 8–10 knihoven třetích stran s nezávislými cykly. Pro jednoho vývojáře je soudržný framework levnější než jednotný jazyk.
- Symfony 7.4 LTS: delší podpora, ale bez first-party billing a AI, víc konfigurace.
- Vlastní framework `remeslobot-php`: zamítnuto, bus factor 1 a agent ho nezná.
- FrankenPHP classic: rovnocenné, jeden kontejner, ale druhý bezpečnostní kanál (Go/Caddy + PHP) a v říjnu 2026 sedm vlastních CVE.

## Consequences

- Upgrade na Laravel 14 v 2027 (L13 security končí 3/2028); Renovate + týdenní rebuild image kvůli PHP patchům.
- Pest 5 vyžaduje PHP ≥ 8.4; to splňujeme.
