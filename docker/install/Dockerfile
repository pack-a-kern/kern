# The release's files for a server: everything that runs the published images, and nothing that builds
# them. No source code, no shell, no program — `FROM scratch` holding one folder, /kern, which a server
# copies out with `docker create` + `docker cp` and never runs. See docs/DEPLOYMENT.md "From a release".
#
# Built and signed by CI with the other images, as ghcr.io/<owner>/kern-install:<version>. A server
# checks that signature before it copies a single file out (first install: by hand, as the docs show;
# every later one: scripts/update.sh, with the verifier the previous release brought).
#
# What a server needs is what compose mounts from the host and what the installer reads. CI extracts
# this image and fails if any path compose mounts is missing (scripts/tests/release-bundle.sh), so this
# list cannot fall behind the compose files.

FROM alpine:3.24.4@sha256:93b41ef40b1677fce8fcc64ff4af09daddfacf5040afde618bc46c1e2d1cc7d4 AS files

# Which release this is and where its images are. Written into /kern/RELEASE, which the installer and
# `make update` read instead of a git tag — there is no git on a server installed this way.
ARG KERN_VERSION
ARG KERN_IMAGES
ARG KERN_IMAGES_SIGNER

WORKDIR /kern

# The compose files a server can run. The `.dev` overlays are removed below: a production COMPOSE_FILE
# never contains one.
COPY compose.yaml ./
COPY compose.services/ compose.services/
# Opt-in only, never in the default COMPOSE_FILE: `make logos` adds it to serve bank logos from a
# host folder. Shipped so that target works on a server; the bundle check does not load it, so its
# host-path mount is not resolved against the image.
COPY compose.logos.yaml ./

# What compose mounts from the host, read-only, into the containers.
COPY docker/postgres/init/ docker/postgres/init/
COPY docker/postgres/pg_hba.conf docker/postgres/
COPY docker/tls/kern-tls.sh docker/tls/
COPY docker/tls/trusted/.gitignore docker/tls/trusted/
COPY docker/clamav/clamd.conf docker/clamav/
COPY docker/openbao/config.hcl docker/openbao/entrypoint.sh docker/openbao/
COPY docker/redis/entrypoint.sh docker/redis/
COPY docker/php/scheduler-healthcheck.php docker/php/
# The folder only: a certificate of the server's own is put there by the installer, never shipped.
COPY docker/caddy/certs/.gitkeep docker/caddy/certs/
# The router a server's installations share (ADR 0035): scripts/router.sh copies these to its own folder.
COPY docker/router/compose.yaml docker/router/router.env.example docker/router/

# The installer, the updater and the signature check; the server's Makefile is docker/install/Makefile.
COPY scripts/install.sh scripts/update.sh scripts/workspace.sh scripts/router.sh scripts/env-file.sh scripts/registry.sh scripts/verify-images.sh scripts/host-addresses.sh scripts/
COPY docker/install/Makefile ./

# The environment file's template: the application's, then each package's.
COPY apps/api/.env.example apps/api/
COPY packages/ /tmp/packages/

RUN set -eu; \
    test -n "$KERN_VERSION" && test -n "$KERN_IMAGES" && test -n "$KERN_IMAGES_SIGNER"; \
    rm -f compose.services/*.dev.yaml; \
    for example in /tmp/packages/*/.env.example; do \
        package="${example#/tmp/packages/}"; \
        mkdir -p "packages/${package%/.env.example}"; \
        cp "$example" "packages/$package"; \
    done; \
    rm -rf /tmp/packages; \
    # compose reads the project folder's .env for COMPOSE_FILE; it is the installation's own file.
    ln -s apps/api/.env .env; \
    # The settings templates of this release, in the order the installer reads them: the updater adds what they
    # set from these alone, not from what an older release left in packages/.
    templates="apps/api/.env.example$(printf ' %s' packages/*/.env.example)"; \
    printf 'KERN_VERSION=%s\nKERN_IMAGES=%s\nKERN_IMAGES_SIGNER=%s\nKERN_ENV_TEMPLATES=%s\n' \
        "$KERN_VERSION" "$KERN_IMAGES" "$KERN_IMAGES_SIGNER" "$templates" > RELEASE

FROM scratch
COPY --from=files /kern /kern
