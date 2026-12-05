#!/bin/sh
set -eu

php artisan config:cache
php artisan storage:link --force
php artisan migrate --force
# Packet preparation is an optimization; a storage/cache issue must not stop the exam server.
if ! php artisan exams:cache-packets; then
    echo 'TOA: cache paket belum siap; aplikasi menggunakan pemuatan soal biasa.' >&2
fi
exec apache2-foreground
