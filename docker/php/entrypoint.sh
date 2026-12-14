#!/bin/sh
set -e

# Start cron in the background.
cron

# Start Apache.
exec "$@"
