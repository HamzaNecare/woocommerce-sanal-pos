#!/bin/sh
# Mağazayı ilk açılışta kurar, sonra WordPress'in zamanlanmış görevlerini çalıştırır.
set -eu
cd /var/www/html

until [ -f wp-config.php ] && wp db check --quiet >/dev/null 2>&1; do
    echo "WordPress bekleniyor..."
    sleep 2
done

if ! wp core is-installed 2>/dev/null; then
    wp core install --url="$WP_URL" --title="Deneme Mağazası" \
        --admin_user="$WP_ADMIN_USER" --admin_password="$WP_ADMIN_PASSWORD" \
        --admin_email="admin@example.test" --skip-email
fi

if ! wp option get pos_router_demo_ready >/dev/null 2>&1; then
    wp rewrite structure '/%postname%/'
    wp plugin is-installed woocommerce || wp plugin install woocommerce ${WC_VERSION:+--version="$WC_VERSION"}
    wp plugin activate woocommerce pos-router
    wp language core install tr_TR --activate
    wp language plugin install woocommerce tr_TR
    wp eval-file /docker/seed.php
    wp rewrite flush
    wp option update pos_router_demo_ready 1
fi

wp eval-file /docker/iyzico.php
echo "Mağaza hazır: $WP_URL"

while true; do
    wp cron event run --due-now --quiet || true
    sleep 15
done
