# Server pieces for each body's own address

The console runs at `edutrustpay.innovakickstarter.com`. Each body can also have:

- **its own sub-address**: `{sub-address}.edutrustpay.innovakickstarter.com`, set on the body by the superadmin
  (a new top-level body gets one from its name);
- **its own domain**: `console.diocese.org`, set by the superadmin once the body owns it.

Both open the body's own sign-in page. The console only sends people to an address once its certificate is in.

## What is installed where

| File here | Installed as | What it does |
|---|---|---|
| `edutrustpay-app.nginx` | `/etc/nginx/snippets/edutrustpay-app.conf` | The console's rules (php8.3), shared by the sites below |
| `edutrustpay-bodies.nginx` | `/etc/nginx/sites-available/edutrustpay-bodies` (enabled) | Port 80 for `*.edutrustpay…`: certificate checks, else https |
| `edutrustpay-bodies-ssl.nginx` | `/etc/nginx/sites-available/edutrustpay-bodies-ssl` | Port 443 for `*.edutrustpay…`; enabled by the script once the certificate exists |
| `edutrustpay-domains.nginx` | `/etc/nginx/sites-enabled/edutrustpay-domains` | Includes `/etc/nginx/edutrustpay-domains/*.conf`, one site per body's own domain |
| `edutrustpay-subdomain-certs` | `/usr/local/sbin/edutrustpay-subdomain-certs` | Certificate `edutrustpay-bodies` listing every sub-address; writes `storage/app/subdomains_covered.txt` |
| `edutrustpay-domain-certs` | `/usr/local/sbin/edutrustpay-domain-certs` | A site and certificate `etp-<domain>` per body's own domain; writes `storage/app/domains_covered.txt` and `domains_state.txt` |

Root's crontab:

```
5-59/10 * * * * /usr/local/sbin/edutrustpay-subdomain-certs
7-59/10 * * * * /usr/local/sbin/edutrustpay-domain-certs
```

`.env`: `BODY_SUBDOMAINS=edutrustpay.innovakickstarter.com` and `SERVER_IP=51.195.137.243`.

DNS (Namecheap, innovakickstarter.com): `A  *.edutrustpay  51.195.137.243`. A body's own domain needs
`A <domain>` and `A www.<domain>` pointing to the same address, created by whoever manages that domain.

## Rules

- Never a catch-all on port 443 other than `*.edutrustpay.innovakickstarter.com`; never a name another site serves.
- Reload nginx only after `nginx -t` passes. Never reload php8.2-fpm (PosInnova) or restart MySQL.
- Sessions stay per address (`SESSION_DOMAIN` unset): signing in on one body's address never signs anyone in on another's.
- Logs: `/var/log/edutrustpay-subdomain-certs.log`, `/var/log/edutrustpay-domain-certs.log`.
