# The HydePHP CLI needs nothing from the base image: the executable carries its own
# PHP runtime. This image exists to make that easy to verify and easy to consume.
FROM alpine:3.20

LABEL org.opencontainers.image.title="HydePHP CLI"
LABEL org.opencontainers.image.description="The HydePHP CLI, a static site generator that needs no PHP and no Composer."
LABEL org.opencontainers.image.source="https://github.com/hydephp/cli"

# The workflow builds one platform at a time and passes the matching release asset.
# linux/amd64 uses hyde-linux-x86_64; linux/arm64 uses hyde-linux-arm64.
ARG ARTIFACT=hyde-linux-x86_64

COPY builds/${ARTIFACT} /usr/local/bin/hyde

# /site is replaced by a bind mount in the documented command. It stays writable by
# any uid so `--user "$(id -u):$(id -g)"` can build a site without root.
RUN chmod 0755 /usr/local/bin/hyde \
    && adduser -D -u 1000 -h /tmp hyde \
    && mkdir -p /site \
    && chmod 0777 /site

WORKDIR /site

# 1000 matches the first user on most Linux machines. When it does not, the
# documented `--user` flag writes the site as the host user instead of root.
USER hyde

ENTRYPOINT ["/usr/local/bin/hyde"]
