#!/bin/bash

# Cron wrapper script for booking expiry, completion, and ID/payment proof retention.
# Example crontab entry (every 15 minutes):
# */15 * * * * /bin/bash /path/to/scripts/cron/expire-bookings.sh

set -e

SCRIPT_DIR="$( cd "$( dirname "${BASH_SOURCE[0]}" )" && pwd )"
ADMIN_DIR="$( cd "$SCRIPT_DIR/../../admin" && pwd )"

cd "$ADMIN_DIR"

/usr/bin/php expire-bookings.php

exit $?
