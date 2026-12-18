Certbot Wrapper
===============

A tool to automate the creation of TLS certificates through Let's Encrypt, and place them in an S3
bucket. This tool makes use of separate config files for each environment, which can be updated 
through git, but the credentials need to be stored and used in a file that is not committed, so they
are not in the git history, or the BASH history on the server.



## Building
Building the image can be done by simply executing:

```bash
bash build.sh
```

It always fetches the newest `debian:12` base image first, but reuses any layers Docker has cached. To rebuild every
layer, e.g. to pick up the latest package updates, add `--no-cache`:

```bash
bash build.sh --no-cache
```

It names the image `certbot-wrapper`. To give it another name, e.g. to push it to your own registry, copy
`.env.example` to `.env`, and set `IMAGE_NAME` in it:

```bash
IMAGE_NAME="registry.example.com/certbot-wrapper:2.0.0"
```

Only that line is read, so nothing else in `.env` runs. Use the same name in the `docker run` command below.

## Executing
To run the image we first need to create a config file

```yaml
email: my.email@gmail.com

dnsProvider:
  name: digitalocean
  apiKey: xxxxxxxxxxxxxxxxx

sites:
  - destFolder: mydomain
    domains:
      - mydomain.com

  - destFolder: some/long/path/myotherdomain
    domains:
      - myotherdomain.co.uk
      - www.myotherdomain.co.uk
```

For those using AWS Route53, one needs to provide the API key ID and scret like so:

```yaml
email: my.email@gmail.com

dnsProvider:
  name: route53
  apiKeyId: AKAIXXXXXXXXXXXX
  apiKey: xxxxxxxxxxxxxxxxx

sites:
  - destFolder: mydomain
    domains:
      - mydomain.com

  - destFolder: some/long/path/myotherdomain
    domains:
      - myotherdomain.co.uk
      - www.myotherdomain.co.uk
```

### Key type
By default, certbot gives a new certificate an ECDSA key on the P-384 curve, and renews an existing one with the type
of key it already has (except on Route53, where certificates are asked for as RSA). To choose the key yourself, set
`keyType` at the top level of the config, to one of:

| `keyType`   | Key                 |
|-------------|---------------------|
| `ecdsa-256` | ECDSA, P-256 curve  |
| `ecdsa-384` | ECDSA, P-384 curve  |
| `rsa-2048`  | RSA, 2048 bits      |
| `rsa-3072`  | RSA, 3072 bits      |
| `rsa-4096`  | RSA, 4096 bits      |

```yaml
keyType: ecdsa-384
```

It applies to every site. When it changes an existing certificate from RSA to ECDSA, or back, certbot issues a new one
on the next run, even if the old one isn't close to expiring. A change of size or curve alone (e.g. `rsa-2048` to
`rsa-4096`) takes effect when the certificate is next renewed. Anything else is refused, naming the allowed values.

The `destFolder` is a relative path the certificates will be placed in, relative to the tls-certs
volume. It also names the certificate in certbot (with any `/` as `_`, so `some/long/path/myotherdomain` is
`some_long_path_myotherdomain`), so each site's files always come from its own certificate. Two `destFolder`s that
would give the same name (e.g. `a/b` and `a_b`) are refused. Each folder, and the files in it, are readable only by the
user that runs the container (`HOST_USER_ID`), as `privkey.pem` is the private key.

If certbot fails for a site, its files in `tls-certs` are left as they were, and the run carries on with the other
sites, then exits with 1.

### Upgrading from before certbot names
Earlier versions let certbot name each certificate after its first domain, and copied it from that name, which went
wrong when two sites shared one: e.g. `*.stuart.page` and `stuart.page` are both `stuart.page` to certbot, which named
the second one `stuart.page-0001`, so the plain `stuart.page` certificate was copied into both folders. Now that each
is named after its `destFolder`, the first run after upgrading issues a new certificate for each site whose
`destFolder` isn't the name certbot gave it before. That's once only, and is well within Let's Encrypt's limits. The
old certificates are left in the `letsencrypt` volume, unused.

... before then being able to copy/paste the following command:

```bash
#!/bin/bash

docker run \
  --privileged \
  --rm \
  --name app \
  -v /var/run/docker.sock:/var/run/docker.sock \
  -v letsencrypt:/letsencrypt \
  -v credentials:/credentials \
  -v ./config.yaml:/config/config.yaml \
  -v ./tls-certs:/tls-certs \
  -e HOST_USER_ID=$(id -u) \
  -e HOST_GROUP_ID=$(id -g) \
  certbot-wrapper
```

### Supported DNS Providers
At the moment, this tool is only tested to work with DigitalOcean, Cloudflare, and Amazon Route53. 
One just needs to change `name: digitalocean` to `name: cloudflare` or `name: route53` for this to work.


## Why No Docker Compose?
This tool relies on docker-in-docker and passthru named volumes. Unfortunately when 
developing with docker-compose, it was prefixing the name of the folder, or the COMPOSE_PROJECT_NAME
on volumes, which was preventing it from working. Finally, there is no way to have docker compose 
*remove* the container after it is done, like is the case with `docker run --rm`. Using the script 
to just run the container is fast, simple, and works.
