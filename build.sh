#!/bin/bash
# Builds the image. Its name is IMAGE_NAME in .env, if there is one (see .env.example), or certbot-wrapper otherwise.
# The .env is only read for IMAGE_NAME, never run, so nothing else in it can run as a command.
# Pass --no-cache to rebuild every layer, e.g. to pick up the latest package updates: bash build.sh --no-cache
set -o errexit -o nounset -o pipefail

BUILD_OPTIONS=(--pull)

for ARGUMENT in "$@"
do
    case "${ARGUMENT}" in
        --no-cache)
            BUILD_OPTIONS+=(--no-cache)
            ;;
        *)
            echo "Unknown option \"${ARGUMENT}\". The only option is --no-cache." >&2
            exit 1
            ;;
    esac
done

DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
IMAGE_NAME="certbot-wrapper"

if [ -f "${DIR}/.env" ]
then
    # The last IMAGE_NAME line, without its quotes, if it has any.
    ENV_IMAGE_NAME=$(
        grep --extended-regexp '^[[:space:]]*IMAGE_NAME=' "${DIR}/.env" \
            | tail --lines=1 \
            | sed --regexp-extended 's/^[[:space:]]*IMAGE_NAME=//; s/^"(.*)"[[:space:]]*$/\1/; s/^'"'"'(.*)'"'"'[[:space:]]*$/\1/' \
            || true
    )

    if [ -n "${ENV_IMAGE_NAME}" ]
    then
        IMAGE_NAME="${ENV_IMAGE_NAME}"
    fi
fi

# A Docker image name, optionally with a registry, a path and a tag, e.g. "programster/certbot-wrapper" or
# "registry.example.com:5000/certbot-wrapper:2.0.0".
if [[ ! "${IMAGE_NAME}" =~ ^[a-z0-9]([a-z0-9._:/-]*[a-z0-9])?$ ]]
then
    echo "IMAGE_NAME \"${IMAGE_NAME}\" isn't a valid image name, e.g. programster/certbot-wrapper." >&2
    exit 1
fi

# --pull fetches the newest debian:12 base image, rather than building on whatever copy is already here.
echo "Building ${IMAGE_NAME}"
docker build "${BUILD_OPTIONS[@]}" --tag "${IMAGE_NAME}" "${DIR}"
