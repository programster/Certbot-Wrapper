#!/bin/bash
# Builds the image, then runs the tests inside it, with no network, so they can never reach Let's Encrypt or a DNS
# provider. Certbot is replaced by testing/fake-certbot.sh. Also checks the real certbot and its plugins are installed.
set -o errexit -o nounset -o pipefail

DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
IMAGE_NAME="certbot-wrapper-tests"

docker build --pull --tag "${IMAGE_NAME}" "${DIR}"

echo "Checking certbot and its DNS plugins are installed"
PLUGINS=$(docker run --rm --network none --entrypoint certbot "${IMAGE_NAME}" plugins --text 2>&1)

for PLUGIN in dns-cloudflare dns-digitalocean dns-route53
do
    if ! grep --quiet "^\* ${PLUGIN}$" <<< "${PLUGINS}"
    then
        echo "certbot's ${PLUGIN} plugin isn't installed." >&2
        exit 1
    fi
done

docker run --rm --network none --entrypoint certbot "${IMAGE_NAME}" --version

docker run \
    --rm \
    --network none \
    --volume "${DIR}/testing:/home/admin/testing:ro" \
    --volume "${DIR}/config.yaml.example:/home/admin/config.yaml.example:ro" \
    --volume "${DIR}/README.md:/home/admin/README.md:ro" \
    --entrypoint php \
    "${IMAGE_NAME}" \
    -d zend.assertions=1 \
    /home/admin/testing/main.php
