FROM debian:13

# certbot's account and certificates, kept between runs in a named volume.
VOLUME /letsencrypt

# Stops apt asking questions (e.g. about config files) while the image is built. An ARG, rather than ENV, so it isn't
# left set in the running container.
ARG DEBIAN_FRONTEND=noninteractive

# Any security updates released since the base image was built, then Debian's own PHP (8.4 in Debian 13), whose
# unversioned packages follow Debian's default version, and Python for certbot.
RUN apt-get update \
    && apt-get dist-upgrade --yes \
    && apt-get install --yes --no-install-recommends \
        ca-certificates composer php-cli php-yaml python3 python3-venv unzip \
    && rm --recursive --force /var/lib/apt/lists/*

# The current certbot, and its plugins for each DNS provider, from PyPI, as Debian's certbot is older, and has no
# DigitalOcean plugin. Each build installs the newest, along with Debian's updates.
RUN python3 -m venv /opt/certbot \
    && /opt/certbot/bin/pip install --no-cache-dir --upgrade pip \
    && /opt/certbot/bin/pip install --no-cache-dir \
        certbot certbot-dns-cloudflare certbot-dns-digitalocean certbot-dns-route53 \
    && ln --symbolic /opt/certbot/bin/certbot /usr/local/bin/certbot

RUN useradd admin
USER admin
COPY --chown=admin:admin src /home/admin/src

# The code in the image can't change, so the class map can be the only place classes are looked for.
RUN cd /home/admin/src \
    && composer install --no-dev --no-interaction \
    && composer dump-autoload --no-dev --classmap-authoritative

USER root
COPY docker/startup.sh /home/admin/startup.sh
CMD ["/bin/bash", "/home/admin/startup.sh"]
