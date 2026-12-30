#!/bin/sh
set -eu

# One process per deployment. Run from the new image before starting replicas.
cd "$(dirname "$0")/.."
exec php artisan migrate --force --no-interaction
