#!/bin/sh
# Docker, profile "chain": starts the Path B signing bridge (docs/setup-docker.md, CHAIN-ARCHITECTURE.md §19).
#   - BRIDGE_SECRET comes from the state volume, where docker/make-env.php generated it once (like APP_KEY), so
#     the PHP containers and the bridge share it and it never appears in docker-compose.yml or `docker inspect`;
#   - BRIDGE_SIGNER_KEY, on the development chain 1337 only, is Ganache's PUBLISHED account 0 key, derived from
#     the public mnemonic (contracts/scripts/dev-accounts.js): the image holds no key. On any other chain it
#     must be given, and the bridge itself refuses a published key there;
#   - the bridge runs in its container network mode (BRIDGE_CONTAINER_NETWORK=1, set by docker-compose.yml).
set -eu

SECRETS=/var/lib/potvms/chain-bridge.env
tries=0
while [ ! -s "$SECRETS" ]; do
    tries=$((tries + 1))
    if [ "$tries" -gt 90 ]; then
        echo "bridge: $SECRETS was never written (does the app container run docker/make-env.php?)" >&2
        exit 1
    fi
    sleep 2
done
set -a
. "$SECRETS"
set +a

if [ -z "${BRIDGE_SIGNER_KEY:-}" ]; then
    if [ "${CHAIN_ID:-1337}" != "1337" ]; then
        echo "bridge: chain ${CHAIN_ID} is not the development chain; set BRIDGE_SIGNER_KEY yourself" >&2
        exit 1
    fi
    BRIDGE_SIGNER_KEY="$(node /app/contracts/scripts/dev-accounts.js --private-key=0)"
    export BRIDGE_SIGNER_KEY
fi

exec node /app/bridge/src/index.js
