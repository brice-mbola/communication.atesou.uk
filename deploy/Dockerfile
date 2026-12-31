FROM php:8.3-apache
RUN docker-php-ext-install pdo_mysql
COPY app/public/ /var/www/html/
COPY app/src/ /var/www/src/
COPY app/bin/ /var/www/bin/
RUN chmod -R a+rX /var/www
