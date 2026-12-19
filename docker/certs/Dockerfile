# The stack's certificate authority — docker/certs/entrypoint.sh, and `openssl` to run it with.
#
# Alpine rather than any image already in the stack: the one job here is issuing certificates, and the
# smallest image that has a current OpenSSL is the one with the least in it besides.
FROM alpine:3.24.4@sha256:93b41ef40b1677fce8fcc64ff4af09daddfacf5040afde618bc46c1e2d1cc7d4

# No package pinned past the base: alpine:3.24.4 ships the zlib (CVE-2026-85091) and musl
# (CVE-2026-107891) fixes the earlier base needed pins for. An exact pin outlives its use — Alpine's
# index drops the build it names, and the image stops building — so a fix the base already has is not
# pinned again.
#
# `apk upgrade` takes the fixes Alpine publishes between base releases: OpenSSL 3.5.10 (CVE-2026-107494,
# CVE-2026-124709) and BusyBox 1.37.0-r32 (CVE-2026-140044) came out after 3.24.4. Unpinned, so it never
# names a build the index later drops. BusyBox 1.37.0-r34 (CVE-2026-38754, HIGH, 2026-12-17; CVE-2026-124747,
# HIGH, 2026-12-19) is a floor, not a pin: a cached upgrade layer kept the older build after each fix was out,
# and the floor fails the build instead.
RUN apk upgrade --no-cache \
    && apk add --no-cache openssl 'busybox>=1.37.0-r34' 'busybox-binsh>=1.37.0-r34' 'ssl_client>=1.37.0-r34'

COPY entrypoint.sh /usr/local/bin/kern-certs

# Root, with CAP_CHOWN and nothing else (compose.yaml): each service's key is handed to the user that
# service runs as, and only root can give a file away.
ENTRYPOINT ["sh", "/usr/local/bin/kern-certs"]
