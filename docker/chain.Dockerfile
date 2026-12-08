# POTVMS chain profile (docs/setup-docker.md, docs/CHAIN-ARCHITECTURE.md §19): the three Node services of the
# blockchain integrity layer, one target each, every package installed from its own package-lock.json.
#   ganache  the guarded development chain (bridge/scripts/dev-chain.js: Ganache 7.9.2 -d, chain 1337, accounts
#            locked, the JSON-RPC guard in front), persisted in the chain-data volume
#   bridge   the Path B signing bridge, in its container network mode (never published)
#   indexer  the event indexer, following the head
# Built by docker-compose.yml only with:  docker compose --profile chain up --build

# Ganache keeps a persisted chain in LevelDB (leveldown, a native module). Its prebuilt binaries are glibc builds
# for arm64 (a musl one exists for x64 only), so this target is Debian-based to run on Apple Silicon as well.
FROM node:24-bookworm-slim AS ganache
WORKDIR /app
# Ganache 7.9.2 is the bridge package's pinned devDependency.
COPY bridge/package.json bridge/package-lock.json bridge/
RUN cd bridge && npm ci --no-audit --no-fund
COPY bridge/scripts bridge/scripts
COPY docker/chain/rpc-health.js docker/chain/rpc-health.js
RUN mkdir -p /data && chown node:node /data
USER node
EXPOSE 8545
HEALTHCHECK --interval=5s --timeout=5s --start-period=30s --retries=30 CMD ["node", "/app/docker/chain/rpc-health.js"]
CMD ["node", "bridge/scripts/dev-chain.js", "--port=8545", "--db=/data", "--host=0.0.0.0", "--allow-host=ganache:8545"]

FROM node:24-alpine AS bridge
WORKDIR /app
COPY bridge/package.json bridge/package-lock.json bridge/
RUN cd bridge && npm ci --omit=dev --no-audit --no-fund
COPY bridge/src bridge/src
# Derives Ganache's PUBLISHED account 0 key from the public mnemonic at start (chain 1337 only; no key in the image).
COPY contracts/scripts/dev-accounts.js contracts/scripts/dev-accounts.js
COPY docker/chain/bridge-start.sh docker/chain/bridge-start.sh
RUN sed -i 's/\r$//' docker/chain/bridge-start.sh && chmod 0755 docker/chain/bridge-start.sh
ENV NODE_PATH=/app/bridge/node_modules
CMD ["/app/docker/chain/bridge-start.sh"]

FROM node:24-alpine AS indexer
WORKDIR /app
COPY indexer/package.json indexer/package-lock.json indexer/
RUN cd indexer && npm ci --omit=dev --no-audit --no-fund
COPY indexer/src indexer/src
USER node
CMD ["node", "indexer/src/index.js"]
