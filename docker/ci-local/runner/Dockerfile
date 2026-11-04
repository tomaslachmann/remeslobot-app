# Runner lokálního CI (#402): náhrada ubuntu-latest s kroky setup-php, setup-node a
# pnpm/action-setup z .github/workflows/ci.yml. Staví se nad image API (PHP 8.5 s rozšířeními
# a Composer z apps/api/Dockerfile), přidá Node 24 s corepackem (pnpm podle packageManager
# v package.json) a psql. Verze z ci.yml ověřuje skript (scripts/ci-local/actions), ne image.
ARG API_IMAGE
FROM node:24-trixie-slim AS node

FROM ${API_IMAGE}
RUN apt-get update \
 && apt-get install -y --no-install-recommends postgresql-client \
 && rm -rf /var/lib/apt/lists/*
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
 && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
 && ln -s ../lib/node_modules/corepack/dist/corepack.js /usr/local/bin/corepack \
 && corepack enable
