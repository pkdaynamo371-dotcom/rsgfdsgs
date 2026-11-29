
FROM php:8.3-apache

# تفعيل Apache Rewrite
RUN a2enmod rewrite

# تثبيت إضافات PHP الأساسية
RUN docker-php-ext-install mysqli pdo pdo_mysql

# مجلد المشروع
WORKDIR /var/www/html

# نسخ ملفات المشروع
COPY . /var/www/html

# صلاحيات الملفات
RUN chown -R www-data:www-data /var/www/html

EXPOSE 80

CMD ["apache2-foreground"]
