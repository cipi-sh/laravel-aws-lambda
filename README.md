# Laravel on AWS Lambda behind CloudFront, with Cipi

A demo of **Cipi Serverless in primary mode**: a whole Laravel 13 app runs on **AWS Lambda** (with [Bref](https://bref.sh)), behind **API Gateway** and **CloudFront**, and is deployed by [Cipi](https://cipi.sh) from an **EC2 server that stays the fallback**. One `git push` deploys the release on the server and on Lambda. One DNS change moves the traffic, one moves it back.

This repository is the app *and* the runbook: from a blank AWS account to the cutover, how to use every part of Cipi Serverless day to day, and how to turn every resource off again when the test is over.

- Guide on cipi.sh: [Run a Laravel app on AWS Lambda behind CloudFront, with your server as fallback](https://cipi.sh/guides/laravel-lambda-primary-cloudfront)
- Prepared following: [Make a Laravel app ready for AWS Lambda](https://cipi.sh/guides/laravel-app-ready-for-lambda)
- Docs: [Lambda (serverless)](https://cipi.sh/docs/serverless) · [AWS: SES and S3](https://cipi.sh/docs/aws) · [cipi.yml](https://cipi.sh/docs/yml)
- Sister demo, **offload mode** (only some routes on Lambda, no DNS change): [cipi-sh/laravel-aws-offload](https://github.com/cipi-sh/laravel-aws-offload)

> [!NOTE]
> Throughout this README the Cipi app is **`shop`**, its domain **`shop.example.com`**, its mail domain **`example.com`** and the region **`eu-south-1`** (Milan). Replace them with yours, in the commands and in [`cipi.yml`](cipi.yml).

## Contents

1. [What you build](#what-you-build)
2. [What the demo app shows](#what-the-demo-app-shows)
3. [Pros and cons of Cipi in primary mode](#pros-and-cons-of-cipi-in-primary-mode)
4. [Before you start](#before-you-start)
5. [Step by step, from installing Cipi to the cutover](#step-by-step-from-installing-cipi-to-the-cutover)
6. [Using Cipi Serverless day to day](#using-cipi-serverless-day-to-day)
7. [cipi.yml: what turns on what](#cipiyml-what-turns-on-what)
8. [RDS, SQS, ElastiCache](#rds-sqs-elasticache)
9. [Turn it all off](#turn-it-all-off)
10. [Costs](#costs)
11. [Troubleshooting](#troubleshooting)
12. [Run it locally](#run-it-locally) · [Repository layout](#repository-layout)

## What you build

```text
                               ┌───────────────────────── your AWS account ─────────────────────────┐
visitor ──► CloudFront ──┬──── build/ · favicon.ico · robots.txt ──► S3  (cipi-lambda-…/assets/shop/)
 (shop.example.com,      ├──── /.well-known/acme-challenge/ ───────► EC2, over HTTP   (Let's Encrypt)
  after the cutover)     ├──── /exports/   (routes_vps) ───────────► EC2, over HTTPS  (nginx + PHP-FPM)
                         └──── everything else ──► API Gateway ──► Lambda  cipi-shop-web:live  (Bref, PHP 8.5)
                                                                     │  private /26 in the server's VPC
                                                                     ▼
                                        EC2 · the Cipi server: MariaDB · Valkey · queue worker · scheduler
                                        SES (mail as example.com) · S3 bucket cipi-shop-… (uploads)
                                        SSM Parameter Store /cipi/shop/* (the .env, encrypted)
```

- **Lambda serves the pages.** CloudFront sends every request to API Gateway, then to the function `cipi-shop-web` on its alias `live`. Static files come from S3, through CloudFront's edge.
- **The server keeps the state.** MariaDB, Valkey, the queue worker and the scheduler stay on EC2. The function reaches them on the server's private address. Nothing in their configuration changes.
- **The server stays a working copy.** It deploys every release, keeps its own certificate and serves `/exports/`. When the DNS points back at it (`failback`), it takes the traffic back. Nothing is redeployed.

## What the demo app shows

Open the dashboard before and after the cutover: only the *This request* card changes.

| On the page | Served by | What it proves |
| --- | --- | --- |
| **This request** card, `/runtime` (JSON) and the `X-Cipi-Runtime` header on every answer | Lambda after the cutover, the server before | Where the request ran: the function, its version (the alias `live`), the instance and its **cold start**, or the server's host and release |
| **Your visits** counter | Session in Valkey | A user signed in on the server is still signed in on Lambda, and the other way round |
| **All visits** counter, rate limits | Cache in Valkey | One cache, one rate-limit budget per visitor, on every instance |
| **Last requests** table | Rows written to the server's MariaDB | Lambda reaches the database on the server's private address. Watch the rows turn to `lambda`, and the instances change as it scales |
| **Scheduler heartbeat** | The server's cron | The scheduler never moves to Lambda |
| **Files** form | S3 bucket of the app's own | A function cannot keep a file. `avatars/` is public through the bucket policy, `documents/` gets signed URLs |
| **Mail** form | Queued by the request, sent by the server's worker through SES | Jobs dispatched on Lambda run on the server. The mail goes out with the app's own SES identity |
| `/lab/timeout?seconds=30` | Lambda | API Gateway's **28-second limit**: the request is cut off on Lambda. Before the cutover, the server answers it |
| `/exports/slow`, `/exports/visits.csv` | The server, also after the cutover | `routes_vps`: streamed answers and work longer than 28 s stay on nginx |
| `sudo cipi serverless run shop -- demo:whereami` | The `cipi-shop-artisan` function | Artisan on Lambda, next to `sudo cipi app artisan shop demo:whereami` on the server |

## Pros and cons of Cipi in primary mode

### Pros

| | |
| --- | --- |
| **One deploy, two targets** | A push deploys the release on the server. Once it passes its health check there, Cipi packages that same release, checks it on the function and only then moves the alias `live`. A release that fails the check never takes traffic, and the deploy says so (urgent notification `serverless_deploy_fail`). |
| **Rollback in a second** | `sudo cipi deploy shop --rollback` moves the server *and* the alias back, without rebuilding. Cipi keeps the last five versions on Lambda. |
| **A fallback that is always current** | The server runs every release and keeps its Let's Encrypt certificate, because CloudFront forwards the ACME challenges to it. `failback` is a DNS change, not a migration. |
| **One `.env`, no keys to paste** | Cipi reads the `.env` with the app's own phpdotenv, puts the values in SSM Parameter Store (SecureString), writes the server's private address in place of `127.0.0.1` and sends the log to CloudWatch. The function's role has the app's SES and S3. You never copy an AWS key. |
| **Least privilege, under your boundary** | Each app's functions run with a role of their own, `cipi-shop-lambda`, created with your `cipi-app-boundary`. The metadata guard keeps the instance role away from the apps' users. Cipi changes and deletes only what it tagged. |
| **State stays simple** | The database, Valkey, the queues and the scheduler stay where they are. No RDS, SQS or Lambda queue workers are needed to start. |
| **CDN for the static files** | `build/` from S3, at CloudFront's edge, cached for a year (Vite's file names change at each build). Each deploy uploads the new files before going live, keeps the old ones, and empties CloudFront's cache. |
| **Configuration as code** | Lambda, SES and S3 are a dozen lines of [`cipi.yml`](cipi.yml), planned and applied all or nothing, and applied after every deploy with auto-apply. |
| **Every interface** | The shell, the web panel (Server → Lambda, App → Lambda), the REST API, the PHP SDK, `cipi-cli` and MCP. Every change is in the server's audit ledger. |
| **No lock-in** | Your AWS account, open-source tooling, no subscription. `sudo cipi serverless eject shop` writes a plain Bref `serverless.yml` of what Cipi made. |

### Cons and limits

| | |
| --- | --- |
| **EC2 and Laravel only** | The functions live in the server's VPC: the server must be an EC2 instance (not Lightsail, not another provider). Symfony, WordPress and the other app types stay on the server. |
| **28 seconds per request** | API Gateway answers within 30 s. Longer work goes to a queue, or to a prefix kept on the server with `routes_vps` (up to 4). |
| **PHP scales, the database doesn't** | Every instance opens its own connection to the server's MariaDB: `concurrency` caps them. RDS and RDS Proxy are not available from Cipi yet ([below](#rds-sqs-elasticache)). |
| **The server is still a single point for state** | If the EC2 instance is down, the pages fail too: the database and Valkey are on it. With `--nat=instance` (the default) the functions also reach the internet through the server. |
| **One availability zone** | The functions' subnet is a `/26` in the server's availability zone. |
| **Payload and protocol limits** | About 4 MB per request and 6 MB per answer through Lambda. No WebSockets (Reverb), server-sent events or streamed answers on Lambda: keep them on the server. |
| **Code changes** | Sessions and cache off `file`, uploads on S3, `trustHosts`, the maintenance flag in the cache, Livewire's temporary disk on S3. This repository has them all; your app needs them too. |
| **Cold starts** | A new instance needs a moment to start, more with a large `vendor/` (220 MB at most, unzipped). More `memory` means more CPU and faster starts. Cipi sends one warm request after each deploy. |
| **What you give up on Lambda** | The app's basic auth (protect it in code), page caching (CloudFront caches only the static files), Cloudflare as a proxy (DNS only, grey cloud), an `.env` over 4 KB once the secrets are moved to SSM. |
| **Two places to look** | CloudWatch for the function (`sudo cipi serverless logs`), the server's logs for the rest. |
| **The cost profile** | You pay per request (Lambda, API Gateway, CloudFront) on top of an EC2 instance that stays on. It pays off with traffic spikes; for steady traffic a larger server can cost less. |
| **DNS is yours** | `cutover` and `failback` check and print the records, you change them. That is on purpose, but it is a manual step. |
| **A new feature** | Try it on a throwaway AWS account first. That is what this demo is for. |

### Primary or offload?

| | Primary (this repository) | [Offload](https://github.com/cipi-sh/laravel-aws-offload) |
| --- | --- | --- |
| What runs on Lambda | Everything, except `routes_vps` | Only the prefixes in `routes` |
| Who receives the request | CloudFront, then API Gateway | nginx on the server, then a local proxy that invokes the function |
| Longest request | 28 s | Up to 15 minutes |
| DNS change | Yes, at the cutover | None |
| Static files | S3 through CloudFront | nginx, as before |
| App basic auth | Not available | Kept: nginx checks it |
| If the server is down | Static files still load; pages fail (database) | Everything fails |
| Going back | `failback` + DNS | `sudo cipi serverless disable` |

## Before you start

- An **AWS account** where you can create EC2 instances and IAM policies. A throwaway account or an AWS Organizations sandbox is ideal: [Turn it all off](#turn-it-all-off) removes everything.
- A **region** where Bref publishes its PHP layers (all the main ones do). The functions, SES and the bucket live in the server's region. CloudFront's certificate is created in `us-east-1` by Cipi, as CloudFront requires.
- A **domain** whose DNS you can edit: an `A` record for the app, three `CNAME` records for SES's DKIM, one `CNAME` per name for the certificate, then the cutover.
- On your laptop: an SSH key, `git`, and `jq` + the AWS CLI if you want to run [`scripts/aws-leftovers.sh`](scripts/aws-leftovers.sh).
- Your own copy of this repository: fork it (or push it to a repository of yours), because the Cipi server deploys from Git.
- **A `composer.lock`.** This repository doesn't carry one yet: in your copy, run `composer update` once (PHP 8.3 or later), then commit and push `composer.lock`, so the server installs exactly what you tested and `doctor` finds Bref in it. Each CI run also keeps the lock it resolved as the `composer-lock` artifact (Actions → the run → Artifacts).

## Step by step, from installing Cipi to the cutover

### 1. Launch the EC2 instance

In **EC2 → Launch instance** ([the full walkthrough](https://cipi.sh/guides/cipi-aws-ec2)):

| Setting | Choose |
| --- | --- |
| AMI | **Ubuntu Server 24.04 LTS** (or 26.04 LTS), from Canonical |
| Instance type | 2 GB of RAM or more: `t4g.small` (Graviton, arm64) or `t3.small` (x86). Cipi picks Bref's layer for the server's architecture |
| Storage | 30 GB gp3 |
| Network | A public subnet of the default VPC, **Auto-assign public IP** on |
| Security group | Inbound 22 (your IP), 80 and 443 (anywhere, IPv4 and IPv6) |

Then **Elastic IPs → Allocate → Associate** it with the instance, and point **`shop.example.com`** at it with an `A` record.

### 2. Install Cipi

```bash
ssh -i ~/Downloads/my-key.pem ubuntu@203.0.113.10
sudo -i
wget -O - https://cipi.sh/setup.sh | bash
```

Paste your **public** SSH key when the installer asks, and keep the credentials it prints. From now on you log in as `cipi`:

```bash
ssh cipi@203.0.113.10
sudo cipi status
sudo cipi php install 8.5          # if it is not installed yet: Bref ships layers for 8.2–8.5
```

### 3. Give the server an IAM role (no access keys)

```bash
sudo cipi aws policy
```

It prints three JSON documents, with your account and region filled in. In the **IAM console**:

1. **Policies → Create policy → JSON**: the first document, named **`cipi-app-boundary`**. The most any app of this server can ever do.
2. **Policies → Create policy → JSON**: the second, named **`cipi-server`**. What Cipi itself may do.
3. **Policies → Create policy → JSON**: the third, named **`cipi-server-lambda`**. **Keep its statements whose `Sid` starts with `Primary`**: primary mode needs them (CloudFront, API Gateway, ACM).
4. **Roles → Create role → AWS service: EC2**: attach `cipi-server` and `cipi-server-lambda`, name the role **`cipi-server`**.
5. **EC2 → the instance → Actions → Security → Modify IAM role**: choose `cipi-server`.

Back on the server:

```bash
sudo cipi aws install              # checks the role, installs the AWS CLI, adds the metadata guard
sudo cipi aws status               # the account, the role, "only root may use it"
```

### 4. Set up Lambda on the server

```bash
sudo cipi serverless setup         # --nat=gateway for a NAT gateway (billed by the hour)
sudo cipi serverless status
```

`setup` creates, in the server's VPC and availability zone: a private `/26` subnet for the functions, two security groups, the functions' way out to the internet (through the server by default), a bucket `cipi-lambda-…` for packages and static files, an IAM user that may only invoke this server's functions, and the local proxy. Run it again at any time: it puts back what is missing.

### 5. Create the app and deploy it on the server

```bash
sudo cipi git github-token ghp_xxx           # optional: Cipi adds the deploy key and the webhook for you
sudo cipi app create --user=shop --domain=shop.example.com \
    --repository=git@github.com:YOU/laravel-aws-lambda.git --branch=main --php=8.5
sudo cipi deploy shop --key                  # no token? add this key to the repository, read-only
sudo cipi deploy shop
sudo cipi ssl install shop
```

Open `https://shop.example.com`: the dashboard says **served by the Cipi server**. Everything that follows changes where it runs, not what it shows.

### 6. Make the environment Lambda-ready

The code of this repository is ready already ([what changed and where](#repository-layout)). The `.env` is the server's, so set the stores both sides can reach:

```bash
sudo cipi app env shop --get=REDIS_PORT                     # the app's Valkey; leave REDIS_HOST=127.0.0.1
sudo cipi app env shop --set=SESSION_DRIVER=redis
sudo cipi app env shop --set=CACHE_STORE=redis
sudo cipi app env shop --set=QUEUE_CONNECTION=redis
sudo cipi app env shop --set=APP_MAINTENANCE_DRIVER=cache
sudo cipi app env shop --set=APP_MAINTENANCE_STORE=redis
sudo cipi app env shop --set=MAIL_FROM_ADDRESS=shop@example.com
sudo cipi worker restart shop
```

Leave `127.0.0.1` in `DB_HOST` and `REDIS_HOST`: on Lambda, Cipi writes the server's private address in its place. Then ask the doctor:

```bash
sudo cipi serverless doctor shop --mode=primary
```

Expect a ✓ for Bref, Laravel, the PHP layer, the database, sessions and cache, and the size of `vendor/`. Files on S3 come with the next step.

### 7. Turn on SES, S3 and Lambda with cipi.yml

Edit [`cipi.yml`](cipi.yml): put your domain in `health.url` and `aws.mail.domain`. Commit, push, let the webhook deploy (or `sudo cipi deploy shop`). Then:

```bash
sudo cipi yml plan shop
```

It lists every change and every blocker: the worker, the scheduler and the health check, then

```text
AWS SES: send mail as example.com
AWS S3: attach a bucket, public: avatars/
Lambda: primary (on), 2048 MB, 28 s, concurrency 20
```

A blocker names what is missing: AWS not set up on the server, a domain that is not the app's, an `env.required` key not in the `.env`. Nothing has changed yet. Apply it, and let every deploy apply it from now on:

```bash
sudo cipi yml apply shop
sudo cipi yml auto shop on
```

The apply, in this order:

1. **SES**: creates the identity of `example.com` with Easy DKIM, the app's IAM user `cipi-shop`, and writes `MAIL_MAILER=ses` and the app's key in the `.env`.
2. **S3**: creates the bucket `cipi-shop-…` (versioning, ACLs off, HTTPS only, `avatars/` public) and writes `FILESYSTEM_DISK=s3` and `AWS_BUCKET`.
3. **Lambda**: creates the role `cipi-shop-lambda` and the function `cipi-shop-web`, packages the live release, moves the `.env` to SSM, checks the function on `/up`, publishes a version on `live`, creates the HTTP API, and asks ACM for a certificate for `shop.example.com`. It **stops there**, and prints the records that prove you own the name.

Deploy once more, so that the server's cached config reads the new `.env` (and the function gets it too):

```bash
sudo cipi deploy shop
```

### 8. Add the DNS records, wait for the certificate

```bash
sudo cipi aws mail shop              # the 3 DKIM CNAME records, verification, the SES sandbox
sudo cipi serverless status shop     # the certificate's CNAME records, then "Certificate: ISSUED"
```

Add both sets at your DNS. They move no traffic. On Cloudflare, add them **DNS only** (grey cloud). ACM usually issues the certificate within minutes of the records being in place, SES verifies the domain within minutes to hours.

> [!IMPORTANT]
> **The SES sandbox.** A new AWS account sends only to addresses verified in SES, 200 a day. To try the mail form, verify your own address in the SES console (Identities → Create identity → Email address), or request production access.

### 9. Create CloudFront

Once `status` says `Certificate: ISSUED`, any of these creates the distribution (with auto-apply, the next push does it for you):

```bash
sudo cipi yml apply shop             # or: sudo cipi serverless enable shop
```

It creates the distribution with four behaviours (the drawing above), copies the static files of `public/` to S3, and prints the CloudFront address, `d111abcdef8.cloudfront.net` in what follows. CloudFront takes a few minutes to deploy it everywhere.

### 10. Try it on the CloudFront address, before moving anyone

API Gateway and CloudFront answer on addresses of their own, and [`bootstrap/app.php`](bootstrap/app.php) trusts only the app's domain. Trust the CloudFront address while you test (and for the cutover's check):

```bash
sudo cipi app env shop --set=APP_TRUSTED_HOSTS=d111abcdef8.cloudfront.net
sudo cipi serverless env sync shop   # the function reads it from its next version
```

```bash
curl -sI https://d111abcdef8.cloudfront.net/ | grep -i x-cipi-runtime
# x-cipi-runtime: lambda; function=cipi-shop-web; version=3; instance=9f2c41ab; cold=yes
curl -s  https://d111abcdef8.cloudfront.net/runtime | jq
curl -sI https://d111abcdef8.cloudfront.net/favicon.ico              # from S3: x-cache: Miss|Hit from cloudfront
sudo cipi serverless logs shop --since=10m
```

Open `https://d111abcdef8.cloudfront.net` in a browser: reload a few times, upload a file, send yourself a mail, try `/lab/timeout?seconds=30`. Your visits counter keeps counting from where the server left it. Real visitors are still on the server.

`/exports/` is the exception: CloudFront passes the visitor's host on to the server, whose certificate and nginx site are `shop.example.com`'s, so it may fail on the CloudFront address. Test it after the cutover.

### 11. Cut over

Lower the TTL of `shop.example.com` the day before if it is long. Then:

```bash
sudo cipi serverless cutover shop
```

It checks that the certificate is issued, that the distribution is deployed, and that `https://d111abcdef8.cloudfront.net/up` answers `200`. Only then does it print:

```text
Point the app's names at CloudFront (lower the TTL first if it is long):
  CNAME  shop.example.com      →  d111abcdef8.cloudfront.net
```

Change the record at your DNS (an apex name needs an `ALIAS`/`ANAME`, Route 53's alias, or Cloudflare's flattened `CNAME`, DNS only). Visitors move as their cached records expire:

```bash
dig +short shop.example.com                      # CloudFront's addresses
curl -sI https://shop.example.com/ | grep -i x-cipi-runtime              # lambda; …
curl -sI https://shop.example.com/exports/visits.csv | grep -i x-cipi-runtime   # server; …
```

Once the domain is on CloudFront, stop trusting the CloudFront address (put it back before another cutover):

```bash
sudo cipi app env shop --unset=APP_TRUSTED_HOSTS
sudo cipi serverless env sync shop
```

**You're live on Lambda.** The next sections are how to live with it, and how to leave.

### 12. Failback (any time)

```bash
sudo cipi serverless failback shop
```

It prints the `A` and `AAAA` records of the server: put them back at your DNS. The server already runs the current release and has a valid certificate. Leave the distribution in place for a day: visitors with cached records still reach CloudFront until their TTL ends. `sudo cipi serverless cutover shop` sends them back to Lambda.

## Using Cipi Serverless day to day

### Deploy, roll back, check

```bash
git push                                         # the webhook deploys: server first, then Lambda
sudo cipi deploy shop                            # the same, by hand
sudo cipi serverless status shop                 # live version, the release it came from, in sync?
sudo cipi deploy shop --rollback                 # server and alias back, in a second
sudo cipi serverless deploy shop                 # retry only the Lambda part (it says why it failed)
sudo cipi serverless deploy shop --force         # publish again a release that already has a version
```

A deploy whose Lambda part fails **ends with an error**: the release is live on the server, the alias keeps the version it had, and the urgent notification `serverless_deploy_fail` says why.

### Change the environment

```bash
sudo cipi app env shop --set=DEMO_LAB=false
sudo cipi app artisan shop config:cache          # the server
sudo cipi serverless env sync shop               # Lambda: SSM, then a new version that reads it
```

Only the parameters that changed are written again. `doctor` warns when the `.env` changed since the last sync. A running instance keeps the values it read when it started: the new version reads the new ones.

### Logs, artisan, the doctor

```bash
sudo cipi serverless logs shop --since=30m --follow          # the app's log (stderr), PHP's errors, duration and memory
sudo cipi serverless run shop -- demo:whereami               # artisan on Lambda (cipi-shop-artisan, 15 min max)
sudo cipi app artisan shop demo:whereami                     # the same command, on the server
sudo cipi serverless logs shop --function=artisan
sudo cipi serverless doctor shop --mode=primary --json       # for scripts
```

Migrations don't need Lambda: they run on the server at each deploy, against the same database.

### Tune it

Change [`cipi.yml`](cipi.yml) and push: with auto-apply, the next deploy applies it.

```yaml
serverless:
  mode: primary
  web:
    memory: 3008          # more CPU, faster cold starts (1769 MB = 1 vCPU)
    timeout: 28
    concurrency: 50       # raise it with the account's Lambda quota, and mind MariaDB's max_connections
  primary:
    assets: [build, favicon.ico, robots.txt, images]
    routes_vps: [/exports/, /reverb/]       # up to 4 prefixes kept on the server
```

`sudo cipi serverless enable shop --memory=3008` does the same from the shell, but with a `serverless:` key in the file, **the file wins** at the next apply. New AWS accounts often have a Lambda concurrency quota of 10 in all: Cipi then runs the function without a reserved cap and `status` says so. Ask for more in Service Quotas → Lambda.

### Maintenance mode, both sides at once

```bash
sudo cipi app artisan shop down --secret=let-me-in      # the flag is in Valkey (APP_MAINTENANCE_DRIVER=cache)
sudo cipi app artisan shop up
```

### From the panel, the API, the CLI, the SDK

- **Web panel**: **Server → Lambda** shows the subnet, the way out, the proxy, the ports and the apps. **App → Lambda** turns it on, shows the live version and the certificate's records, offers the CloudFront address to try, **Cutover** and **Failback**, deploys, syncs the environment, runs the doctor, reads the logs and shows the `serverless.yml` of `eject`.
- **REST API** (tokens with `serverless-view` / `serverless-manage`):

  ```bash
  curl -s -H "Authorization: Bearer $CIPI_TOKEN" https://api.your-cipi-server.example/api/apps/shop/serverless | jq '.data | {mode, alias_version, release, in_sync}'
  curl -s -X POST -H "Authorization: Bearer $CIPI_TOKEN" https://api.your-cipi-server.example/api/apps/shop/serverless/deploy
  ```

- **cipi-cli**, from your laptop: `cipi-cli serverless status shop`, `cipi-cli serverless logs shop --since=30m`, and `cipi-cli serverless doctor shop --mode=primary`, which exits with 1 when something fails: a gate for CI.
- **PHP SDK**: `$cipi->serverless()->get('shop')['data']['alias_version']`, `$cipi->jobs()->wait($cipi->serverless()->cutover('shop'))`.
- **MCP**: the `Serverless` tool gives an AI assistant status, doctor and logs (`serverless-view`), deploy and the environment (`serverless-manage`). Turning Lambda on or off and the cutover are not MCP actions.

`run` and `uninstall` exist only at the server's shell. Every change, from any of them, is in the audit ledger: `sudo cipi audit --days=1`.

### Leave Cipi, keep the function

```bash
sudo cipi serverless eject shop > serverless.yml
```

A `serverless.yml` for plain Bref, with the same function, memory, timeout, subnet, security group and environment. Secrets stay in SSM as `bref-ssm:/cipi/shop/…` references. Nothing changes on AWS.

## cipi.yml: what turns on what

| Key in [`cipi.yml`](cipi.yml) | Turns on | Same as |
| --- | --- | --- |
| `aws.mail.domain: example.com` | An SES identity (Easy DKIM), the app's IAM user, `MAIL_MAILER=ses` | `sudo cipi aws mail shop on --domain=example.com` |
| `aws.storage.public: [avatars/]` | A bucket of the app's own, `avatars/` public, `FILESYSTEM_DISK=s3` | `sudo cipi aws storage shop on --public=avatars/` |
| `serverless.mode: primary` | Role, functions, SSM parameters, API Gateway, ACM certificate, CloudFront | `sudo cipi serverless enable shop --mode=primary` |
| `serverless.web.*` | Memory, timeout, concurrency | `--memory`, `--timeout`, `--concurrency` |
| `serverless.primary.assets`, `routes_vps` | What CloudFront takes from S3, what it sends to the server | `--assets`, `--routes-vps` |
| `workers.queues`, `schedule`, `health` | The worker, the cron, the health check the deploy and the cutover use | `sudo cipi worker`, `sudo cipi health set` |

- **Without an `aws:` or `serverless:` key, the file changes nothing.** With one, the file decides: what it leaves out under `aws:` is turned off (detached, never deleted), and `serverless: false` turns Lambda off.
- The first apply in primary mode stops at the certificate. The next one creates CloudFront. The cutover stays a command.
- Check the file before you push, with the very parser the server runs: [`scripts/validate-cipi-yml.sh`](scripts/validate-cipi-yml.sh) (CI runs it on every pull request). `sudo cipi yml plan shop` adds what only the server knows: AWS set up, the app's domains, a cut-over app.

## RDS, SQS, ElastiCache

`cipi.yml` turns on **SES** (`aws.mail`), **S3** (`aws.storage`) and **Lambda** (`serverless`). The names `aws.database` (RDS), `aws.cache` (ElastiCache) and `aws.queues` (SQS) are reserved for the next phases of [RFC 0001](https://github.com/cipi-sh/cipi/blob/master/rfcs/0001-aws-resources-and-lambda.md), and the validator refuses them today:

```text
✗ aws.database: not available yet — this Cipi wires aws.mail (SES) and aws.storage (S3)
```

So this demo keeps the state on the server, which is how Cipi Serverless is designed to start: the function reaches MariaDB and Valkey on the server's private address, through forwarding sockets, and the jobs it dispatches land in Valkey, where the server's worker runs them. What it means in practice:

- **Database connections** are the limit to watch: keep `concurrency` under what MariaDB allows (`max_connections`, 151 by default), with room for PHP-FPM and the workers.
- **Queues**: `QUEUE_CONNECTION=redis`, a worker from `workers.queues`. Horizon works too.
- **Cache and sessions**: the app's Valkey ([isolated per app](https://cipi.sh/guides/laravel-valkey-cache-sessions) if you like: `sudo cipi valkey isolate shop`).

When those keys land, the RFC's schema adds them next to what is here, with `aws.database.proxy: auto` putting RDS Proxy in front of the functions. Until then, an RDS instance you create yourself in the server's VPC works as any external database: point `DB_*` at it with `sudo cipi app env`, and allow the functions' security group (`cipi-lambda-…`) in its security group. Cipi then neither creates, migrates nor deletes it: it is yours to turn off.

## Turn it all off

Follow the order: each step undoes what the one before it relies on. What is billed while it exists is marked 💲.

### 1. Traffic back to the server

```bash
sudo cipi serverless failback shop               # prints the A/AAAA records: put them back at your DNS
dig +short shop.example.com                      # wait until it answers the server's Elastic IP
```

`disable` is refused while the app is cut over. Wait for the old TTL to pass.

### 2. Lambda off for the app 💲

```bash
sudo cipi serverless disable shop
```

Deletes the CloudFront distribution (it has to be disabled first: about 15 minutes), the CloudFront function, the API, the certificate, the functions `cipi-shop-web` and `cipi-shop-artisan`, their log groups, the role `cipi-shop-lambda` and the parameters `/cipi/shop/*`. The app keeps running on the server, as before.

The `cipi.yml` way: `serverless: false`, commit, deploy (with auto-apply on).

### 3. SES and S3 detached, then deleted 💲

```bash
sudo cipi aws mail shop off                      # the app's earlier mail settings come back
sudo cipi aws storage shop off                   # back to the server's disk
```

The `cipi.yml` way: an empty `aws:` key (every service it leaves out is turned off):

```yaml
aws:
serverless: false
```

Turning off **never deletes**. Deleting is for the server's shell only:

```bash
# Empty the bucket first, old versions included: S3 console → cipi-shop-… → Empty
sudo cipi aws storage shop destroy --confirm=shop
sudo cipi aws mail shop destroy --confirm=shop
```

The app's IAM user `cipi-shop` is deleted with the last resource it had.

### 4. Lambda off the server 💲

```bash
sudo cipi serverless uninstall
```

Removes what `setup` made: the proxy, the forwarding sockets, the firewall rules, the bucket `cipi-lambda-…`, the invoke-only user, the NAT (instance route or gateway), the security groups and the subnet. Lambda keeps the network interfaces of deleted functions for up to about 20 minutes: if a step stops there, `uninstall` says so. Run it again later.

### 5. AWS off the server

```bash
sudo cipi aws uninstall                          # the metadata guard and the server's AWS settings
```

### 6. The AWS console 💲

1. **EC2 → the instance → Actions → Security → Modify IAM role**: none. Then **IAM → Roles**: delete `cipi-server`. **IAM → Policies**: delete `cipi-server-lambda`, `cipi-server`, `cipi-app-boundary`.
2. **EC2 → Instances**: terminate the instance (its root EBS volume goes with it, unless you changed *Delete on termination*).
3. **EC2 → Elastic IPs**: release the address. **An Elastic IP left unattached is billed by the hour.**
4. **EC2 → Snapshots / Volumes**: delete any you made.
5. **SES**: delete the email address identities you verified by hand for the sandbox.
6. **Your DNS**: delete the DKIM `CNAME` records, the certificate's `CNAME` records and the app's records.

### 7. Check that nothing is left

```bash
./scripts/aws-leftovers.sh eu-south-1
```

Read-only. It lists, in the server's region and in `us-east-1`, what Cipi's `aws` and `serverless` commands create: instances with the `cipi-server` role, unattached Elastic IPs and volumes, NAT gateways, subnets, security groups, Lambda's network interfaces, functions, log groups, SSM parameters, HTTP APIs, CloudFront distributions and functions, certificates, `cipi-*` buckets, SES identities, IAM users, roles and policies. It exits with 0 when nothing is left. Check **Billing → Bills** the next day too.

## Costs

AWS bills your account directly; Cipi charges nothing.

| Kind | What | While the demo is idle |
| --- | --- | --- |
| Fixed | The EC2 instance, its EBS disk, the Elastic IP (also when unattached) | Billed |
| Fixed, if chosen | A NAT gateway (`--nat=gateway`): hourly and per GB | Billed |
| Per use | Lambda (requests, GB-seconds), API Gateway, CloudFront, S3, SES, CloudWatch Logs (kept 14 days) | A few cents, often inside the free tier |
| Free | SSM standard parameters, ACM certificates | — |

## Troubleshooting

| What you see | What to do |
| --- | --- |
| `yml plan` blocks: AWS is not set up | `sudo cipi aws install`, after attaching the role (step 3) |
| `enable` says Bref is missing, or has no layer for the app's PHP | The release must have `bref/bref` 3 in `composer.lock`: deploy this repository again. `app.php` must be 8.2–8.5 |
| The certificate stays `PENDING_VALIDATION` | A record is missing or proxied: `sudo cipi serverless status shop` lists them again. On Cloudflare, DNS only |
| `cutover` says the test URL answered `404` | `APP_TRUSTED_HOSTS` doesn't have the CloudFront address, or the function didn't read it yet: `sudo cipi serverless env sync shop` |
| `cutover` says `400` or `419` | The same, or a session cookie bound to the domain (`SESSION_DOMAIN`): allow the CloudFront address while testing |
| An error page from CloudFront or API Gateway | `sudo cipi serverless logs shop --since=15m`: the function failed, ran out of time or memory, or is at its concurrency |
| `/lab/timeout?seconds=30` fails | That's the point: 28 s is the limit in primary mode. Queue the work, or keep the prefix in `routes_vps` |
| The page loads without styles | The file isn't under an asset CloudFront serves: add its folder to `serverless.primary.assets` |
| Uploads vanish | They were written to the function's disk: `FILESYSTEM_DISK` must be `s3` (`aws.storage` in `cipi.yml`), and the config rebuilt (`sudo cipi deploy shop`) |
| The mail stays `queued` | The worker: `sudo cipi worker restart shop`, and `QUEUE_CONNECTION=redis`. `failed` with *Email address is not verified*: the SES sandbox |
| The function cannot reach the database | `sudo cipi serverless status` lists the open ports. After changing `DB_*` or `REDIS_*`: `sudo cipi serverless env sync shop` |
| `uninstall` stops at the subnet or a security group | Lambda still holds network interfaces of deleted functions: run it again in about 20 minutes |

More in the [docs' troubleshooting](https://cipi.sh/docs/serverless#troubleshooting) and the [guide's](https://cipi.sh/guides/laravel-lambda-primary-cloudfront#troubleshooting).

## Run it locally

```bash
composer run setup          # composer install, .env, key, SQLite, migrations, npm build
php artisan serve
php artisan schedule:work   # the heartbeat
php artisan queue:work      # the mail jobs (MAIL_MAILER=log writes them to storage/logs)
```

Locally it says **served by the Cipi server**: it is the code path the server runs. The tests: `php artisan test`.

## Repository layout

What makes this app Lambda-ready, file by file ([the checklist](https://cipi.sh/guides/laravel-app-ready-for-lambda#checklist)):

| File | What it does for Lambda |
| --- | --- |
| [`composer.json`](composer.json) | `bref/bref` 3, `bref/laravel-bridge`, `bref/secrets-loader`; `aws/aws-sdk-php` (SES) and `league/flysystem-aws-s3-v3` (S3) |
| [`cipi.yml`](cipi.yml) | Worker, scheduler, health check, SES, S3, Lambda in primary mode |
| [`bootstrap/app.php`](bootstrap/app.php), [`config/app.php`](config/app.php) | `trustHosts`: only the app's domain and `APP_TRUSTED_HOSTS` may serve it; `/up` for the health check |
| [`.env.example`](.env.example) | `APP_MAINTENANCE_DRIVER=cache`, `APP_TRUSTED_HOSTS`, `DEMO_*` |
| [`app/Support/Runtime.php`](app/Support/Runtime.php), [`app/Http/Middleware/AddRuntimeHeader.php`](app/Http/Middleware/AddRuntimeHeader.php) | Where a request runs: Lambda's variables, `/tmp` per instance, the `X-Cipi-Runtime` header |
| [`app/Http/Controllers/UploadController.php`](app/Http/Controllers/UploadController.php), [`app/Models/Upload.php`](app/Models/Upload.php) | Files on the default disk (S3), no ACLs, public prefix or signed URLs, 3 MB at most |
| [`app/Http/Controllers/MailController.php`](app/Http/Controllers/MailController.php), [`app/Jobs/SendRuntimeReport.php`](app/Jobs/SendRuntimeReport.php) | Dispatched on Lambda, run by the server's worker, sent through SES |
| [`app/Http/Controllers/ExportController.php`](app/Http/Controllers/ExportController.php) | Streamed answers under `/exports/`, kept on the server by `routes_vps` |
| [`routes/console.php`](routes/console.php) | The scheduler's heartbeat; `demo:whereami` for `serverless run` |
| [`scripts/validate-cipi-yml.sh`](scripts/validate-cipi-yml.sh) | `cipi.yml` checked with Cipi's own parser |
| [`scripts/aws-leftovers.sh`](scripts/aws-leftovers.sh) | What is still on the AWS account after the teardown (read-only) |

## License

MIT. Cipi is open source: [github.com/cipi-sh/cipi](https://github.com/cipi-sh/cipi) · [cipi.sh](https://cipi.sh)
