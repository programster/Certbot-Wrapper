#!/bin/bash
# Stands in for certbot in the tests, so they need no network or Let's Encrypt account. It logs each call to
# FAKE_CERTBOT_LOG, and:
# - "register" creates an account in --config-dir.
# - "certonly" waits FAKE_CERTBOT_SECONDS (to show runs overlap), then creates the certificate's files in --config-dir,
#   or fails, like a rate limit, for any --cert-name in the comma-separated FAKE_CERTBOT_FAIL.
set -o errexit -o nounset -o pipefail

COMMAND="$1"
shift
ARGUMENTS=("$@")
CONFIG_DIR=""
CERT_NAME=""
CREDENTIALS_FILE=""

for (( INDEX = 0; INDEX < ${#ARGUMENTS[@]}; INDEX++ ))
do
    case "${ARGUMENTS[${INDEX}]}" in
        --config-dir) CONFIG_DIR="${ARGUMENTS[$((INDEX + 1))]}" ;;
        --cert-name) CERT_NAME="${ARGUMENTS[$((INDEX + 1))]}" ;;
        --dns-cloudflare-credentials|--dns-digitalocean-credentials) CREDENTIALS_FILE="${ARGUMENTS[$((INDEX + 1))]}" ;;
    esac
done

{
    echo "${COMMAND} $* START=$(date +%s.%N)"

    if [ -n "${CREDENTIALS_FILE}" ]
    then
        echo "credentials ${CERT_NAME}: $(stat --format=%a "${CREDENTIALS_FILE}") $(cat "${CREDENTIALS_FILE}")"
    fi

    echo "aws ${CERT_NAME}: ${AWS_ACCESS_KEY_ID:-none} ${AWS_SECRET_ACCESS_KEY:-none}"
} >> "${FAKE_CERTBOT_LOG}"

case "${COMMAND}" in
    register)
        ACCOUNT_DIR="${CONFIG_DIR}/accounts/acme-v02.api.letsencrypt.org/directory/fakeaccount"
        mkdir -p "${ACCOUNT_DIR}"
        echo '{"fake": true}' > "${ACCOUNT_DIR}/private_key.json"
        chmod 400 "${ACCOUNT_DIR}/private_key.json"
        echo "Account registered."
        ;;
    certonly)
        echo "Requesting a certificate for ${CERT_NAME}"
        sleep "${FAKE_CERTBOT_SECONDS:-0}"

        if [[ ",${FAKE_CERTBOT_FAIL:-}," == *",${CERT_NAME},"* ]]
        then
            echo "An unexpected error occurred: urn:ietf:params:acme:error:rateLimited :: too many certificates"
            exit 1
        fi

        ARCHIVE_DIR="${CONFIG_DIR}/archive/${CERT_NAME}"
        LIVE_DIR="${CONFIG_DIR}/live/${CERT_NAME}"
        mkdir -p "${ARCHIVE_DIR}" "${LIVE_DIR}"

        for FILE in cert chain fullchain privkey
        do
            echo "${FILE} for ${CERT_NAME}" > "${ARCHIVE_DIR}/${FILE}1.pem"
            ln --symbolic --force "../../archive/${CERT_NAME}/${FILE}1.pem" "${LIVE_DIR}/${FILE}.pem"
        done

        echo "Successfully received certificate."
        ;;
    *)
        echo "fake-certbot.sh doesn't know ${COMMAND}" >&2
        exit 2
        ;;
esac
