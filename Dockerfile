FROM php:8.4-apache

RUN docker-php-ext-install -j"$(nproc)" pdo_mysql

COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/entrypoint.sh /usr/local/bin/bibliotheque-entrypoint
COPY public /var/www/app/public
COPY src /var/www/app/src
COPY android/bibliotheque.apk /var/www/app/android/

RUN chmod 755 /usr/local/bin/bibliotheque-entrypoint \
 && chmod -R a+rX /var/www/app

ENV DATA_DIR=/data
VOLUME /data
EXPOSE 80

HEALTHCHECK --interval=30s --timeout=10s --start-period=60s --retries=3 \
  CMD curl -fsS -o /dev/null http://127.0.0.1/login.php || exit 1

ENTRYPOINT ["bibliotheque-entrypoint"]
CMD ["apache2-foreground"]
