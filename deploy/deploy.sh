#!/usr/bin/env bash
# Deploys the checked-out code on the production server. deploy.yml runs it
# over SSH right after `git pull` in $STACK_DIR/src; by hand it is:
#
#   cd /opt/stacks/apps/fitness/src && git pull --ff-only origin main && bash deploy/deploy.sh
#
# STACK_DIR is the directory holding the compose file, with this repository
# checked out in $STACK_DIR/src and mounted into the containers at /var/www.
set -euo pipefail

STACK_DIR="${STACK_DIR:-/opt/stacks/apps/fitness}"
APP_CONTAINER="${APP_CONTAINER:-fitness-app}"
SCHEDULER_CONTAINER="${SCHEDULER_CONTAINER:-fitness-scheduler}"

cd "$STACK_DIR"

# Rebuilds any service built from a Dockerfile, so a change to the PHP
# version or system packages lands with the code that needs it.
docker compose up -d --build

# vendor/ lives in the mounted checkout, so it is installed in place.
docker exec "$APP_CONTAINER" composer install --no-dev --optimize-autoloader --no-interaction --no-progress
docker exec "$APP_CONTAINER" php artisan migrate --force

# The scheduler keeps the old code loaded until it restarts.
if docker ps --format '{{.Names}}' | grep -qx "$SCHEDULER_CONTAINER"; then
    docker restart "$SCHEDULER_CONTAINER" > /dev/null
fi

echo "Deployed $(git -C "$STACK_DIR/src" rev-parse --short HEAD)"
