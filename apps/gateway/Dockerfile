# Gateway (#219, ADR 0034) pro docker compose. Image nese jen závislosti gateway a kontraktu
# (build z kořene repa kvůli lockfile workspace); zdrojáky připojí compose, TypeScript spouští tsx.
FROM node:24-slim
ENV COREPACK_ENABLE_DOWNLOAD_PROMPT=0
RUN corepack enable
WORKDIR /repo
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml .npmrc ./
COPY apps/gateway/package.json apps/gateway/
COPY packages/contracts/package.json packages/contracts/
RUN pnpm install --frozen-lockfile --filter @remeslobot/gateway...
WORKDIR /repo/apps/gateway
CMD ["pnpm", "exec", "tsx", "src/main.ts"]
