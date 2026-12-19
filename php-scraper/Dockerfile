FROM php:8.2-cli

RUN apt-get update && apt-get install -y \
    git unzip libzip-dev libxml2-dev libcurl4-openssl-dev libssl-dev wget poppler-utils \
    libpng-dev \
    tesseract-ocr tesseract-ocr-rus \
    && docker-php-ext-install pdo_mysql zip xml curl bcmath gd
# ДОБАВЛЕНО: требуется для GD
# Копируем composer.phar (скачайте с https://getcomposer.org/composer.phar)
COPY composer.phar /usr/local/bin/composer   
RUN chmod +x /usr/local/bin/composer         

WORKDIR /var/www/html

# ИЗМЕНЕНО: composer.json теперь лежит в корне php-scraper/
COPY composer.json /var/www/html/composer.json
COPY composer.lock /var/www/html/composer.lock
RUN composer install --no-interaction --prefer-dist  
RUN composer dump-autoload --no-interaction --optimize

# Копируем код и конфиги
COPY src/ /var/www/html/src/
COPY config/ /var/www/html/config/   

# Создаём папки для хранения файлов (добавлены cache и logs)
RUN mkdir -p /var/www/storage/documents /var/www/storage/reports /var/www/storage/cache /var/www/storage/logs

EXPOSE 8000
CMD ["php", "-S", "0.0.0.0:8000", "-t", "/var/www/html"]