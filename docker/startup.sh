#!/bin/bash
# Stops at the first failure, so the certificates are never copied out as the wrong user.
set -o errexit -o nounset -o pipefail

/bin/bash /home/admin/src/remap-user.sh

exec php /home/admin/src/main.php /config/config.yaml
