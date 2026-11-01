---
status: proposed
---

# Hosting na Hetzner Cloud v Německu, docker compose a zálohy mimo server

Produkce běží na jednom Hetzner Cloud serveru v Norimberku nebo Falkensteinu (CX33: 4 vCPU, 8 GB, 8,99 €/měs. bez DPH k 30. 10. 2026) s docker compose (`caddy`, `app`, `worker`, `scheduler`, `postgres`, `redis`). Soubory jsou v Hetzner Object Storage (S3 kompatibilní, 6,49 €/měs. včetně 1 TB). Zálohy Postgresu (pgBackRest s WAL archivací do Object Storage v jiné lokalitě, Helsinki) a nočně šifrovaný `pg_dump`. Obnova je zdokumentovaná a vyzkoušená v CI jednou týdně (obnova poslední zálohy do dočasného kontejneru a kontrola počtu řádků). Staging je druhý menší server se stejným compose.

Firewall Hetzner: ven jen 80/443 a SSH z allowlistu; Postgres a Redis jen v interní síti compose. Secrety mimo git (`.env` na serveru vytvořený wizardem, šablona `.env.example` v repu). Deploy = pull konkrétního digestu z GHCR, žádný build na serveru.

E-maily přes Amazon SES v `eu-central-1` (Laravel driver vestavěný, 0,10 $ za 1 000 e-mailů, inbound pro budoucího e-mailového agenta). AI přes Mistral (ADR 0019). Stripe (SCC) a Cloudflare Turnstile (zpracovatel) jsou jediní zpracovatelé mimo EU.

## Considered Options

- Laravel Cloud (Frankfurt, managed Postgres přes Neon): méně provozu, ale vyšší a hůř předvídatelná cena, americký provozovatel a méně kontroly nad RLS a rozšířeními. Rozumná volba, pokud provoz serveru začne žrát čas.
- Scaleway (managed PostgreSQL v Paříži/Amsterdamu): dražší pro malý start, smysl při přechodu na managed DB.
- Postmark pro e-maily: zamítnuto, zpracování jen v USA a bez plánu na EU.

## Consequences

- Provoz databáze je na nás (upgrady minor verzí, monitoring disku). Zmírňuje to `infra/` wizard a runbook.
- Jeden server = žádná HA. Pro MVP akceptovatelné, cíl obnovy 2 hodiny.
