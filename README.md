# Kern

Kern is a self-hosted tax workspace for Romania. It keeps a taxpayer's documents, reads them,
follows the SPV inbox and the law, and works out what is owed, all on a server you run.

It runs as one Docker Compose stack:

- **Laravel** with an Inertia/React interface;
- **Postgres** with pgvector, and **Redis**;
- **OpenBao**, the key vault for the encrypted taxpayer data;
- **ClamAV**, which scans every upload;
- a **Python** processing service, for document AI;
- a **Playwright** browser worker, for SPV sign-in;
- **Caddy** at the edge, for TLS;
- optionally **HAProxy** in front, when several installations share one server
  ([Several installations on one server](#several-installations-on-one-server)).

---

## A look inside

Everything below runs against one taxpayer's own records, on your own server. These are the
installation's own screens, filled with sample data.

<p align="center">
  <img src="docs/screenshots/dashboard.png" alt="Kern dashboard — net worth, deposits by bank, and interest to come" width="920">
</p>

<table>
  <tr>
    <td width="50%" valign="top">
      <img src="docs/screenshots/deposits.png" alt="Accounts and term deposits, each with its bank"><br>
      <sub><b>Accounts</b> — term deposits, cash and other accounts, each with its bank.</sub>
    </td>
    <td width="50%" valign="top">
      <img src="docs/screenshots/holdings.png" alt="Investment holdings of shares and government bonds"><br>
      <sub><b>Investments</b> — your bonds and shares: what each cost, what it is worth, what it paid.</sub>
    </td>
  </tr>
  <tr>
    <td width="50%" valign="top">
      <img src="docs/screenshots/documents.png" alt="The document inbox for the active taxpayer"><br>
      <sub><b>Documents</b> — every document for the active taxpayer, from any device.</sub>
    </td>
    <td width="50%" valign="top">
      <img src="docs/screenshots/market.png" alt="The market: BVB-listed shares and bonds, and government bonds"><br>
      <sub><b>Market</b> — government bonds and the shares and bonds listed on the Bucharest Stock Exchange.</sub>
    </td>
  </tr>
</table>

---

## Before you start

You need:

- **A Linux server** with Docker, Docker Compose v2 (`docker compose version` must answer), `make`
  and `openssl`. Installing from source also needs `git` and `npm`.
- **Memory.** About 7 GB of container limits with everything on one machine, or about 3 GB with the
  database, cache, vault and scanner on other machines. The installer shows the figure for your
  answers before it changes anything.
- **Object storage that speaks S3**, such as AWS S3, MinIO or Garage. You need an `https://` endpoint, an
  access key pair and two buckets: one for documents and one for uploads waiting for the virus scan.
  **Kern ships no object storage of its own**, so this has to exist first.
- **Optionally, a domain name pointed at the server**, for a certificate that browsers trust. Without
  one, the site works on the server's IP address with a certificate from its own CA. Browsers warn
  about it until that CA is imported (see [After installing](#after-installing)).

---

## Install on a server

There are two ways to install. Both run the same installer, `scripts/install.sh`, which:

1. asks about ten questions;
2. generates every secret;
3. writes `apps/api/.env` (mode 600);
4. starts the stack and runs the migrations;
5. creates the first administrator;
6. checks every service. If one it was told to run does not answer, the install fails.

### A. From a release (recommended)

Here the server gets no source code and builds nothing. A release is six images that CI built,
scanned and signed: the five the stack runs, and `kern-install`, which holds only the files that run
them (compose files, the installer, the updater, the signature check and the `.env` template). The
router, when used, is HAProxy's own image, pinned by its digest.

```bash
# 1. Sign in to the registry, if the packages are private: a token with only `read:packages`.
docker login ghcr.io -u <github-user>

# 2. Check that the release's files were signed by this repository's CI, at exactly this tag.
#    cosign reads the signature from the registry itself, so it is handed the login from step 1:
#    the file `docker login` wrote, read-only, read as you (it is readable by its owner only).
VERSION=0.1.3
docker run --rm \
  -v "$HOME/.docker/config.json:/docker/config.json:ro" -e DOCKER_CONFIG=/docker \
  -u "$(id -u):$(id -g)" -e HOME=/tmp \
  ghcr.io/sigstore/cosign/cosign:v3.1.4@sha256:0f06154836d2de34f887a5c273506d52ca43edaa1d9e53e6510fa78a48f69c2d \
  verify \
  --certificate-identity "https://github.com/pack-a-kern/kern/.github/workflows/ci.yml@refs/tags/v$VERSION" \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com \
  "ghcr.io/pack-a-kern/kern-install:$VERSION" >/dev/null && echo "signed by CI"

# 3. Only then copy them out, and install.
id=$(docker create "ghcr.io/pack-a-kern/kern-install:$VERSION" x)
docker cp "$id:/kern" kern && docker rm "$id"
cd kern
make install
```

- Replace `0.1.3` with the release you want. The releases are listed on the repository's
  **Tags** page.
- Step 2 is the one check you make by hand: everything after it is done by the files it checked.
  The installer refuses every image whose signature is not this repository's CI, for exactly that
  release, and nothing starts. The checks have to reach Sigstore's public services
  (`*.sigstore.dev`).
- With private packages, cosign in step 2 needs your `docker login` too: add
  `-v ~/.docker/config.json:/docker/config.json:ro -e DOCKER_CONFIG=/docker -u "$(id -u):$(id -g)" -e HOME=/tmp`
  right after `--rm`. It is read-only and gone when the check ends; the installer does the same.
- No git, npm or source code is needed.

### B. From source

This builds every image on the server from the checkout. It needs `npm`, and takes longer.

```bash
git clone https://github.com/pack-a-kern/kern.git
cd kern
make install
```

### What the installer asks

| Question | Answers |
|---|---|
| What does it run? | TaxOS · Companies (the company register) · both — see [Workspaces](#workspaces) |
| How will the site be reached? | By IP address (a certificate from its own CA) · a domain with ports 80 and 443 open (Let's Encrypt) · a domain behind Cloudflare's proxy (Let's Encrypt over DNS, with a Cloudflare API token) · a domain with a certificate you already have |
| Will other installations share this server? | Only for a domain. Yes (the default): a router owns ports 80 and 443 for every installation here · No: this one publishes them itself |
| Database, Redis, key vault, virus scanner | Install it here · use one I already run (no scanner without TaxOS) |
| Object storage | Its `https://` endpoint, key pair and two bucket names |
| Document AI, SPV automation | Install it here · use one I already run · skip it (not asked without TaxOS) |
| Email | An SMTP server · skip it, and mail is written to the log |
| First administrator | An email address and a password |

Before it changes anything, it shows a summary and waits for a **yes**.

Any address on another machine must be `https://`. If that machine's certificate comes from a
private CA, the installer asks for the CA's certificate file.

---

## After installing

Open the address the installer printed and sign in as the administrator.

```bash
docker compose exec app php artisan kern:health   # every service, and whether it answers
make smoke                                        # is the login page up
docker compose ps                                 # every container should be "healthy"
```

**Reached by IP address?** The site's certificate comes from the installation's own CA. Export the
CA once and import it into each browser or device as a trusted authority. The warnings then stop,
renewals included:

```bash
make tls-ca      # writes kern-ca.crt
```

**Back up the key vault's volume.** It is the one thing that cannot be recovered. Lose it, and every
encrypted field in the database stays unreadable for good.

**Bank logos (optional).** A logo shows beside each bank, read from a folder you fill — none ship
with the app. Point it at a folder on the host, served read-only, so you can add to it later without
copying into the container:

```bash
make logos DIR=/srv/kern/bank-logos   # map the folder; make logos-off unmaps it
```

Name each file after its bank — its BIC's first eight characters (`BTRLRO22.svg`) or its LEI — in a
country folder (`RO/`, `BG/`, …), as SVG, WebP or PNG. Add or replace files any time, then press
**Read again** on the banks settings screen. No restart, no copy.

**Every secret is in `apps/api/.env`.** That file is not in git. Don't copy it anywhere else.

### Workspaces

An installation runs **TaxOS** (a person's own taxes), **Companies** (the public register of Romanian
companies), or both. `KERN_WORKSPACES` in `apps/api/.env` lists them, e.g. `taxos,companies`; there is no
default. A workspace not listed loads nothing: no page, route, task, permission or container. With both, a
person switches between them in the sidebar (ADR 0034).

```bash
make workspace-on NAME=companies     # its tables, permissions and containers; nothing is imported yet
make workspace-off NAME=companies    # nothing is deleted; workspace-on brings it back as it was
make workspace-purge NAME=companies  # once off: all it holds, after "delete companies" is typed. Irreversible.
```

Each refuses while a task runs. The last workspace cannot be switched off. Purging TaxOS deletes every
taxpayer, document and file it holds — only under its own folders — and keeps the audit trail. It also deletes
the roles TaxOS created (Accountant, Viewer) and takes back what it gave Admin.

**What belongs where.** One sign-in and one list of users serve every workspace; the rest is each workspace's own.

| | Shared by every workspace | TaxOS only | Companies only |
|---|---|---|---|
| **Pages** | My account, Audit, Administration (Settings, Users, Jobs, Tasks) | Taxpayers, records, documents, declarations, law | The register, search, procurement, **API** (accounts, keys, reference) |
| **Roles** | Super admin, Admin | Accountant, Viewer | none — Super admin only, by design |
| **Settings** | AI provider, browser, security | FX, SPV, documents, banks… | — |
| **Tasks screen** | — | TaxOS's scheduled tasks | the register's imports |
| **Notifications** | — | deposit maturity, statement imports… | — |

- **Not installed means not there.** A workspace left out of `KERN_WORKSPACES` has no tables, routes, settings,
  AI tasks, permissions or roles — a Companies-only installation has no Accountant or Viewer at all.
- **Both installed: each shows its own.** The server, not only the screen, decides what the workspace a person is
  in lists and accepts: in Companies, a TaxOS setting, notification switch, AI task or role is not shown and a
  change to it is refused. It still applies, and a TaxOS role a person holds is kept. Someone who may enter no
  workspace sees only the shared pages and settings.
- **Who enters Companies:** a super administrator only. To anyone else its pages answer "not found", before
  sign-in is even asked for, so they do not learn the pages exist.
- **The register's API** (`/companies/api-access`): its plans, accounts and keys, and the reference for whoever
  calls it. A key's secret is shown once, when it is made.

### Several installations on one server

Workspaces share one sign-in and one database. When they must not — TaxOS for a client and the register for the
public, each with its own users, data and domain — install twice, in two folders, on the same server. Only one
program can own ports 80 and 443, so a **router** (HAProxy) sits in front and sends each connection to the
installation whose domain was asked for (ADR 0035):

```
https://tax.example.com        ──►  router  ──►  /srv/kern-tax        (TaxOS)
https://companies.example.com  ──►  router  ──►  /srv/kern-companies  (Companies)
```

- It reads only the domain name and passes the encrypted traffic through. It holds no certificate or key; each
  installation keeps its own certificates and renews them itself.
- A domain no installation registered is refused. There is no default to fall into.
- One visitor cannot take every installation offline: connections are capped per visitor address.
- The visitor's real address reaches the installation (login throttling and the audit log see the visitor, not
  the router). A forged one sent around the router is refused.
- It runs from its own folder (`/srv/kern-router` by default) and is never given the Docker socket.

The installer asks *"Will other installations share this server?"* (yes by default, for a domain). Example, two
installations on one server:

```bash
# Once, so the router's folder can be written by the user who runs make:
sudo mkdir -p /srv/kern-router && sudo chown "$(id -un)" /srv/kern-router

cd /srv/kern-tax       && make install    # answers: TaxOS, tax.example.com, share → yes (creates the router)
cd /srv/kern-companies && make install    # answers: Companies, companies.example.com, share → yes (adds a route)
```

Afterwards, from an installation's folder:

```bash
make router-status    # is the router running, and which domain goes where
make router-join      # put an existing installation behind the router (a few seconds offline)
make router-leave     # back to its own ports 80 and 443; refused while another installation still uses the router
make router-update    # the router on this release's pinned image; make update does it too
```

An installation reached by IP address cannot be routed (an address carries no name) and keeps its own ports. The router
needs Docker Compose 2.24 or later (the installer and `make router-join` check).
Two installations on **different** servers need none of this. `docs/DEPLOYMENT.md` §2 has the details.

---

## Update

**Installed from a release:**

```bash
make update VERSION=0.2.0
```

This fetches the new release's files and checks their signature with the checker already on the
server, before one file is copied in. Then it pulls the new images and checks theirs. If either check
fails, nothing changes. If both pass, it runs the migrations, recreates only the containers whose
image changed, and health-checks the result. Behind the router, it brings the router to the new release
first. Settings the new release brought are added to `apps/api/.env` at their defaults, and listed by name; nothing already in it, and none of your certificates, is changed. To go back, run the same steps with the older version; note that a
migration is not undone by this.

**Installed from source:**

```bash
git pull
(cd apps/api && npm ci && npm run build)     # before the images: the edge image copies the built assets
make build
make install ARGS=--repair
```

---

## When something is wrong

```bash
make install ARGS=--repair
```

This asks nothing and writes no secrets. Against the installation that is already there, it:
- starts the stack;
- waits for the database;
- runs any pending migrations;
- syncs roles and permissions;
- runs the health check again.

It never overwrites `apps/api/.env`. Running the plain installer twice is refused for the same
reason.

```bash
make logs SERVICE=app                 # or queue, edge, postgres …
docker compose ps
```

---

## Development

For working on the code. This shape mounts your checkout into the containers, adds Mailpit, opens
Postgres and Redis on host ports and turns debug on. **Never use it on a machine others can reach.**

You need Docker, Docker Compose v2, `make`, and Node 20 with `npm`. You don't need PHP on the host:
composer runs inside the PHP 8.5 image.

```bash
git clone https://github.com/pack-a-kern/kern.git
cd kern

make env                 # writes apps/api/.env from every .env.example, development shape
```

Fill in the empty values in `apps/api/.env`. Each one has a sentence above it saying what it is, and
`docs/DEPLOYMENT.md` §4 explains them in detail. Generate secrets rather than typing them:
`openssl rand -hex 24` for passwords and tokens, and `base64:$(openssl rand -base64 32)` for
`APP_KEY`.

Then:

```bash
make vendor                                  # PHP dependencies, into apps/api/vendor
(cd apps/api && npm ci && npm run build)     # the frontend
make up                                      # start the stack
make migrate                                 # the schema
docker compose exec app php artisan kern:access:sync
docker compose exec app php artisan kern:admin:create you@example.com
```

PHP edits show up on the next request. After changing `apps/api/.env`, run `make reload`. After a
frontend change, run `npm run build` again.

### Tests and checks

```bash
make test              # PHP, Python and browser-worker suites, in their own images; needs nothing running
make check             # frontend, PHP lint/static analysis/tests and each package alone, against the running stack
make check-php-pg      # the suites that need real Postgres (uses the kern_test database, never kern)
make test-installer    # the installer's answers, written to a scratch file
make test-router       # the router: its configuration, then two installations behind one (needs Docker and curl)
make pins              # which pinned images have a newer upstream build
```

CI runs all of this on every push. It also runs secret scanning, dependency audits, and a
vulnerability scan of each image. Change requests go to this repository.

---

## Packages

Kern is a modular monolith. Each package is self-contained — it installs on its own, carries its own
README, tests and migrations, and reaches the others only through contracts, DTOs and events
(`deptrac` enforces the boundaries).

| Package | What it does |
|---|---|
| [`kern/platform`](packages/platform) | The security spine every application is built on — identity, tenancy, encryption, key management. Knows nothing about tax. |
| [`kern/legislation`](packages/legislation) | Reads a law from the source that publishes it and keeps every version it was ever shown — "what did this article say on 14 March 2023, and who says so". |
| [`kern/tax-romania`](packages/tax-romania) | Romanian tax for an individual (*persoană fizică*): the taxpayer, the wallet and deposits, the fiscal parameters read from the law, and the tax engine. |
| [`kern/investments`](packages/investments) | Government bonds for people (Fidelis, Tezaur) and the shares and bonds listed on the BVB — what each pays and when, with the source of every fact. |
| [`kern/documents`](packages/documents) | A tenant's documents from arrival to the moment a figure is read off one — upload in parts, quarantine, virus scan, encryption at rest, a text layer. |
| [`kern/notifications`](packages/notifications) | Notices for the application: an in-app bell, and the device's own notifications over Web Push. |
| [`kern/audit`](packages/audit) | An append-only, hash-chained audit log: each entry carries the hash of the one before it, so a tampered row is detectable. |
| [`kern/companies`](packages/companies) | The public record of a Romanian company, by CUI — the register, financial statements, public procurement — and API access to it. The Companies workspace. |
| [`kern/operations`](packages/operations) | The background tasks: each package declares its own in code, config says when, an administrator may only pause one; every run recorded. |

---

## Where to read more

| | |
|---|---|
| `docs/DEPLOYMENT.md` | Every container, every variable, secrets and keys, installing by hand |
| `docs/ESSENTIALS.md` | One page for anyone changing the code: the rules, the known traps, how to run things fast |
| `docs/ARCHITECTURE.md` | Module map and boundaries |
| `docs/STATUS.md` | What exists, what is in progress, what is blocked |
| `docs/SECURITY-FINDINGS.md` | Audit findings, and the controls verified sound |
| `BLUEPRINT.md` | The source of truth for the design |
