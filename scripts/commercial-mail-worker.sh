#!/bin/sh
# Process the durable commercial outbox without depending on browser activity.
APP_DIR=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
while true; do
    php "$APP_DIR/php/process-commercial-mail.php" --quiet || true
    sleep 60
done
