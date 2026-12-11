FROM php:8.2-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends libonig-dev \
    && docker-php-ext-install pdo_mysql mbstring opcache \
    && a2enmod rewrite headers \
    && sed -i 's/Listen 80/Listen 8080/' /etc/apache2/ports.conf \
    && sed -i 's/<VirtualHost \\*:80>/<VirtualHost *:8080>/' /etc/apache2/sites-available/000-default.conf \
    && printf '\ndate.timezone=UTC\nexpose_php=Off\n' >> /usr/local/etc/php/conf.d/going-merry.ini \
    && rm -rf /var/lib/apt/lists/*

ENV PORT=8080
WORKDIR /var/www/html
COPY . /var/www/html

RUN mkdir -p /var/www/html/assets/uploads/videos \
    && chown -R www-data:www-data /var/www/html/assets/uploads \
    && chmod -R 755 /var/www/html/assets/uploads

EXPOSE 8080
