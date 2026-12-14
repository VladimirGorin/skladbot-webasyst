#!/bin/sh
set -e

# Запускаем cron в фоне
cron

# Запускаем основную команду (apache)
exec "$@"
