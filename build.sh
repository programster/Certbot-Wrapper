#!/bin/bash
# Builds the image for the release the current commit is tagged with (e.g. 2.1.0), tagging it with that version
# and latest, so an image's tag always says which commit it was built from. It refuses to build an untagged commit,
# or one with uncommitted changes, as the image wouldn't match the tag.
#
# The image's name (without a tag) is IMAGE_NAME in .env, if there is one (see .env.example), or certbot-wrapper
# otherwise. The .env is only read for IMAGE_NAME, never run, so nothing else in it can run as a command.
#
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
            | sed --regexp-extended \
                's/^[[:space:]]*IMAGE_NAME=//; s/^"(.*)"[[:space:]]*$/\1/; s/^'"'"'(.*)'"'"'[[:space:]]*$/\1/' \
            || true
    )

    if [ -n "${ENV_IMAGE_NAME}" ]
    then
        IMAGE_NAME="${ENV_IMAGE_NAME}"
    fi
fi

# A Docker image name without a tag, optionally with a registry (and port) and a path, e.g.
# "programster/certbot-wrapper" or "registry.example.com:5000/certbot-wrapper". The tag comes from git.
if [[ ! "${IMAGE_NAME}" =~ ^([a-z0-9.-]+(:[0-9]+)?/)?[a-z0-9]([a-z0-9._/-]*[a-z0-9])?$ ]]
then
    echo "IMAGE_NAME \"${IMAGE_NAME}\" isn't a valid image name without a tag, e.g. programster/certbot-wrapper." >&2
    echo "Leave the tag off, as it's taken from the commit's git tag." >&2
    exit 1
fi

# Anything not committed (including new files that aren't ignored) would be built into the image, but not be in the
# release it's tagged as.
if [ -n "$(git -C "${DIR}" status --porcelain)" ]
then
    echo "There are uncommitted changes, so the image wouldn't match the release. Commit or stash them first." >&2
    exit 1
fi

# The commit's release tags (e.g. 2.1.0), highest first. A commit can have several, when an image was rebuilt with no
# change to the code, just to pick up security updates, and the highest is the newest release.
VERSION=$(
    git -C "${DIR}" tag --points-at HEAD \
        | grep --extended-regexp '^[0-9]+\.[0-9]+\.[0-9]+$' \
        | sort --version-sort --reverse \
        | head --lines=1 \
        || true
)

# Without a release tag, a pre-release one (e.g. 2.0.0-alpha1), which is never tagged as latest, so nothing that pulls
# latest gets it.
IS_PRE_RELEASE=0

if [ -z "${VERSION}" ]
then
    VERSION=$(
        git -C "${DIR}" tag --points-at HEAD \
            | grep --extended-regexp '^[0-9]+\.[0-9]+\.[0-9]+-(alpha|beta|rc)[0-9]+$' \
            | sort --version-sort --reverse \
            | head --lines=1 \
            || true
    )

    IS_PRE_RELEASE=1
fi

if [ -z "${VERSION}" ]
then
    echo "The current commit has no release tag (e.g. 2.1.0, or 2.1.0-alpha1 for a pre-release), so there's no" >&2
    echo "version to give the image. Tag it first, e.g. git tag 2.1.0" >&2
    exit 1
fi

# --pull fetches the newest debian:13 base image, rather than building on whatever copy is already here.
if [ "${IS_PRE_RELEASE}" -eq 1 ]
then
    echo "Building ${IMAGE_NAME}:${VERSION}, a pre-release, so not tagging it as latest"
    docker build "${BUILD_OPTIONS[@]}" --tag "${IMAGE_NAME}:${VERSION}" "${DIR}"
    echo "Built ${IMAGE_NAME}:${VERSION}. To publish it, push the tag and the image:"
    PUBLISH_COMMAND="cd \"${DIR}\" && git push origin ${VERSION} && docker push ${IMAGE_NAME}:${VERSION}"
else
    echo "Building ${IMAGE_NAME}:${VERSION}"
    docker build "${BUILD_OPTIONS[@]}" --tag "${IMAGE_NAME}:${VERSION}" --tag "${IMAGE_NAME}:latest" "${DIR}"
    echo "Built ${IMAGE_NAME}:${VERSION} and ${IMAGE_NAME}:latest. To publish them, push the tag and both images:"
    PUBLISH_COMMAND="cd \"${DIR}\" && git push origin ${VERSION}"
    PUBLISH_COMMAND="${PUBLISH_COMMAND} && docker push ${IMAGE_NAME}:${VERSION} && docker push ${IMAGE_NAME}:latest"
fi

echo "${PUBLISH_COMMAND}"
