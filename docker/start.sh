#!/bin/sh

# Render binds to the $PORT environment variable. Default to 80 if not set.
PORT=${PORT:-80}

# Update Apache configuration to listen on the correct port
sed -i "s/80/$PORT/g" /etc/apache2/sites-available/000-default.conf /etc/apache2/ports.conf

# Run Laravel optimizations and link storage
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan storage:link

# Run pending migrations. Never seed here: the demo seeder is for local
# development only and refuses to run in production.
php artisan migrate --force

# Fix permissions for the web server after artisan commands ran as root
chown -R www-data:www-data /var/www/storage /var/www/bootstrap/cache

# PROCESS_ROLE=web runs only Apache (when the worker and scheduler run
# elsewhere). The default runs Apache, the queue worker and the scheduler
# together under supervisord.
if [ "${PROCESS_ROLE:-all}" = "web" ]; then
    exec apache2-foreground
fi
exec /usr/bin/supervisord -c /etc/supervisor/conf.d/nexus.conf
