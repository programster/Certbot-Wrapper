Certbot Wrapper
===============

- [About](#about)
- [Building](#building)
- [Releases and tags](#releases-and-tags)
- [Configuration](#configuration)
- [Running](#running)
- [Let's Encrypt's rate limits](#lets-encrypts-rate-limits)
- [Upgrading to 2.0.0](#upgrading-to-200)
- [Testing](#testing)

## About
A tool to automate the creation and renewal of TLS certificates from Let's Encrypt, using DNS
challenges, so the server it runs on doesn't need to be reachable from the internet, and wildcard
certificates (e.g. `*.example.com`) work. It proves each domain is yours by adding a TXT record
through your DNS provider's API (DigitalOcean, Cloudflare or Amazon Route53), then copies each
certificate's files (`cert.pem`, `chain.pem`, `fullchain.pem` and `privkey.pem`) into a folder of
its own, inside the `tls-certs` folder you mount into the container. What happens to them after that
(e.g. uploading them somewhere, or reloading a web server) is up to you.

It runs [certbot](https://certbot.eff.org/) inside its own container, for several certificates at
once, so a run with many certificates due takes about as long as the slowest one, rather than all of
them one after another. It needs no access to Docker on the host, and no special privileges.

The config holds no secrets: each DNS provider's credentials are read from environment variables
the config names, so the config can be kept in git.

## Building
Images are only built from a release: a commit tagged in git with a version number, e.g. `2.1.0`,
with nothing uncommitted. Tag the commit, then build it:

```bash
git tag 2.1.0
bash build.sh
```

It tags the image with the version and `latest`, then prints the command that pushes the git tag
and both images. It refuses to build a commit with no release tag, or with uncommitted changes
(including new files that aren't ignored), as the image wouldn't match the release.

It always fetches the newest `debian:13` base image first, but reuses any layers Docker has cached.
To rebuild every layer, e.g. to pick up the latest package updates and the newest certbot, add
`--no-cache`:

```bash
bash build.sh --no-cache
```

It names the image `certbot-wrapper`. To give it another name, e.g. to push it to Docker Hub or your
own registry, copy `.env.example` to `.env`, and set `IMAGE_NAME` in it, without a tag, as the
tag comes from git:

```bash
IMAGE_NAME="programster/certbot-wrapper"
```

Only that line is read, so nothing else in `.env` runs. Use the same name in the `docker run`
command below.

## Releases and tags
Each release is tagged in git with a version number, e.g. `2.1.0`, and `build.sh` gives the image
built from it the same tag (`programster/certbot-wrapper:2.1.0`), as well as `latest`, so an
image's tag always says which commit it was built from. Use a version tag to stay on a release
you've tested, or `latest` (with `docker pull`, or `docker run --pull always`) to keep up to date.

An image can need rebuilding with no change to the code here, just to pick up security updates to
Debian, PHP or certbot. Such a rebuild is a new patch release, tagged on the same commit as the one
before, e.g. `2.1.1` on the commit that's already `2.1.0`, so one commit can have several patch
tags. `build.sh` uses the highest, and `--no-cache` makes sure the updates are installed:

```bash
git tag 2.1.1
bash build.sh --no-cache
```

A release can be tried out first as a pre-release, tagged e.g. `2.1.0-alpha1`, `2.1.0-beta1` or
`2.1.0-rc1`. `build.sh` builds it like a release, but never tags it as `latest`, so nothing that
pulls `latest` gets it until it's tagged as a release, e.g. `2.1.0` on the same commit.

## Configuration
The config is a YAML file. [config.yaml.example](config.yaml.example) has every setting:

```yaml
email: my.email@example.com

dnsProviders:
  - name: do
    type: digitalocean
    tokenEnvVar: DIGITALOCEAN_TOKEN

  - name: aws
    type: route53
    accessKeyIdEnvVar: AWS_ACCESS_KEY_ID
    secretAccessKeyEnvVar: AWS_SECRET_ACCESS_KEY

sites:
  - destFolder: mydomain
    dnsProvider: do
    domains:
      - mydomain.com
      - "*.mydomain.com"

  - destFolder: some/long/path/myawsdomain
    dnsProvider: aws
    domains:
      - myawsdomain.com
```

| Setting        | Required | What it is                                                      |
|----------------|----------|-----------------------------------------------------------------|
| `email`        | Yes      | The email Let's Encrypt sends expiry warnings to.               |
| `keyType`      | No       | The type of key every certificate is given (see below).         |
| `maxParallel`  | No       | How many certificates to fetch at once, 1 to 20. Defaults to 5. |
| `dnsProviders` | Yes      | The DNS providers the sites use, each with a `name`.            |
| `sites`        | Yes      | The certificates to fetch.                                      |

### DNS providers
Each DNS provider has a `name`, which sites refer to it by, a `type`, and the names of the
environment variables its credentials are read from. Several providers can be of the same type,
e.g. two Cloudflare accounts, each with its own name and token.

| `type`         | Credentials                                       | Other settings    |
|----------------|---------------------------------------------------|-------------------|
| `cloudflare`   | `tokenEnvVar`: a token that can edit the zone's DNS | `propagationTime` |
| `digitalocean` | `tokenEnvVar`: a token that can write to domains    | `propagationTime` |
| `route53`      | `accessKeyIdEnvVar`, `secretAccessKeyEnvVar`        |                   |

For `route53`, they name the two parts of an AWS access key that can change the hosted zones.

`propagationTime` is how many seconds to wait, after adding the TXT records, for them to reach
every DNS server, before Let's Encrypt checks them. It defaults to 30. Route53 has no
`propagationTime`, as certbot waits for Route53 to report that the change has reached its servers.

A provider no site uses is refused, as are API keys written in the config itself.

### Sites
Each site is one certificate, for the `domains` listed, proved through the DNS provider named in
`dnsProvider`. Its files are copied into `destFolder`, a path relative to the `tls-certs` folder,
whose parts can only have letters, digits, dots, dashes and underscores. The folder, and the files
in it, are readable only by the user that runs the container (`HOST_USER_ID`), as `privkey.pem` is
the private key. Two sites with the same set of domains are refused, as they'd get the same
certificate.

### Key type
Every certificate gets an ECDSA key on the P-384 curve, unless `keyType` says otherwise:

| `keyType`   | Key                 |
|-------------|---------------------|
| `ecdsa-256` | ECDSA, P-256 curve  |
| `ecdsa-384` | ECDSA, P-384 curve  |
| `rsa-2048`  | RSA, 2048 bits      |
| `rsa-3072`  | RSA, 3072 bits      |
| `rsa-4096`  | RSA, 4096 bits      |

When it changes a certificate from RSA to ECDSA, or back, certbot issues a new one on the next run,
even if the old one isn't close to expiring. A change of size or curve alone (e.g. `rsa-2048` to
`rsa-4096`) takes effect when the certificate is next renewed.

Anything in the config that isn't valid, including a setting it doesn't know (e.g. a misspelt
one), stops the run before anything is fetched, with a message saying what and where. Settings
starting with `x-` are the exception, and are ignored anywhere in the config, so other tools that
read the same file can keep values of their own in it, e.g. an ID for each site (`x-id`).

## Running
Pass each environment variable the config names to the container. `--env NAME`, with no value,
passes it on from your shell, so the secret isn't written on the command line:

```bash
docker run \
  --rm \
  --volume letsencrypt:/letsencrypt \
  --volume ./config.yaml:/config/config.yaml:ro \
  --volume ./tls-certs:/tls-certs \
  --env HOST_USER_ID=$(id -u) \
  --env HOST_GROUP_ID=$(id -g) \
  --env DIGITALOCEAN_TOKEN \
  --env AWS_ACCESS_KEY_ID \
  --env AWS_SECRET_ACCESS_KEY \
  certbot-wrapper
```

The `letsencrypt` volume keeps certbot's Let's Encrypt account and certificates between runs, so
each run only renews the certificates that are due, and skips the rest in a second or two. Each
site's output is labelled with its `destFolder`, as several run at once.

If certbot fails for a site, its files in `tls-certs` are left as they were, and the run carries on
with the other sites, then exits with 1, listing the sites that failed.

## Let's Encrypt's rate limits
Let's Encrypt [limits](https://letsencrypt.org/docs/rate-limits/) how many accounts and certificates
can be requested. Fetching several at once is designed around them:

- **One account for every site.** Certbot locks the folder it keeps its certificates in while it
  runs, so each site has a folder of its own, but they all share one Let's Encrypt account, copied
  into each, as Let's Encrypt only allows 10 new accounts per IP address every 3 hours.
- **Renewals are exempt.** Certificates are only renewed when certbot says they're due (using Let's
  Encrypt's renewal information where it can), and renewals don't count towards most limits.
- **No retries.** A site that fails isn't retried in the same run, as Let's Encrypt only allows 5
  failed validations per domain an hour. A rate limit is named as one in the output, and the next
  run tries again.
- **No duplicates.** Two sites for the same set of domains are refused, as Let's Encrypt only allows
  5 certificates a week for the same set.
- **A limit on how many run at once** (`maxParallel`), which keeps the DNS providers' APIs from
  being sent too many requests at once (DigitalOcean's allows 250 a minute).

The limits that can still be reached are for new certificates (not renewals): 50 a week for the
same registered domain (e.g. `example.com` and all its subdomains), and 300 new orders every 3 hours
for the account. Adding more new sites than that at once means some fail until the limit refills,
and succeed on a later run.

## Upgrading to 2.0.0
2.0.0 runs certbot inside its own container, rather than starting a certbot container through the
host's Docker, and changes the config:

1. **Move the DNS provider into `dnsProviders`,** give it a `name`, and set `dnsProvider` to that
   name in each site. `name` becomes `type`, and `propagationTime` moves from the top of the config
   into the provider.
2. **Move the API key out of the config,** into an environment variable, named by `tokenEnvVar` (or
   `accessKeyIdEnvVar` and `secretAccessKeyEnvVar` for Route53), and pass it to the container. Then
   delete the key from the config, and if the config was ever in git, replace the key, as it's still
   in the history.
3. **Remove `--privileged`, the Docker socket and the `credentials` volume** from the `docker run`
   command, as none of them are needed. The `credentials` volume can be deleted:
   `docker volume rm credentials`.
4. **Route53 certificates are now ECDSA P-384 by default,** rather than RSA. Set `keyType: rsa-2048`
   to keep them RSA.

Each certificate now has a folder of its own in the `letsencrypt` volume (in `sites/`), so the first
run after upgrading issues each certificate again. That's once only, and counts as a renewal, so
it's well within Let's Encrypt's limits. The account in the volume is kept, and the old
certificates' folders (`archive`, `live`, `renewal`, `csr` and `keys`) are left unused, and can be
deleted.

## Testing
The tests run inside the image, with no network, and with a stand-in for certbot, so they never
reach Let's Encrypt or a DNS provider. They check the config, fetching several certificates at once,
and that this README lists every key type and DNS provider type:

```bash
bash testing/run-tests.sh
```
