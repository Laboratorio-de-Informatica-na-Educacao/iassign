# Official MoodleHQ PHP 8.3 Apache image (PHP >= 8.3.37, patched against PHP2Shell).
FROM docker.io/moodlehq/moodle-php-apache:8.3

# Raise memory and execution limits for course restores and keep upload progress disabled.
RUN { \
        echo "memory_limit = 512M"; \
        echo "max_execution_time = 300"; \
        echo "session.upload_progress.enabled = Off"; \
    } > /usr/local/etc/php/conf.d/zz-moodle-test.ini

# Download the target Moodle release directly from the official repository.
ARG MOODLE_REF=v4.5.17
RUN rm -rf /var/www/html/* \
    && git clone --depth 1 --branch "${MOODLE_REF}" https://github.com/moodle/moodle.git /var/www/html \
    && rm -rf /var/www/html/.git \
    && mkdir -p /var/www/moodledata \
    && chown -R www-data:www-data /var/www/html /var/www/moodledata

COPY entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 80
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
