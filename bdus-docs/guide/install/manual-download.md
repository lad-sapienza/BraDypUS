---
title: Manual installation
---

# Manual installation (without Docker)

Use this approach only on servers where Docker is not available: it needs
administrator access to configure two web servers. The
[container images](/guide/install/containers) are the recommended way.

## Requirements

See [System requirements](/guide/environment/system-requirements) for the
full list of PHP extensions and server requirements.

## 1. Get the source

```bash
git clone https://github.com/lad-sapienza/BraDypUS.git
cd BraDypUS
```

Or download the ZIP from GitHub Releases and unzip it.

## 2. Install the backend (bdus-api)

```bash
cd bdus-api
composer install --no-dev
cd ..
```

## 3. Build the frontend (bdus-app)

```bash
cd bdus-app
npm install
npm run build
```

This produces `bdus-app/dist/` with the static Vue SPA.

## 4. Configure the web servers

Use the same layout as the container images:

- **Apache** runs the API (`bdus-api/`) and listens **only on `127.0.0.1`**;
- **Nginx** faces the users: it serves the built frontend and passes to Apache
  only the API requests and the map layers.

The examples assume the source is in `/var/www/bradypus`.

::: danger The API folder holds your data
`bdus-api/` contains the databases, the uploaded files, the backups and the secrets
(`projects/`), plus caches and logs. Never publish it as the document root of a
public site, and do not replace its `.htaccess` or write your own rewrite rules:
the file shipped with the source is what closes `projects/`, `cache/` and `logs/`.
:::

### Apache (the API)

Enable `mod_rewrite` (`a2enmod rewrite`), then add a virtual host:

```apache
Listen 127.0.0.1:8080

<VirtualHost 127.0.0.1:8080>
    DocumentRoot /var/www/bradypus/bdus-api

    <Directory /var/www/bradypus/bdus-api>
        # Required: without it the shipped .htaccess is ignored
        # and every file in this folder can be downloaded
        AllowOverride All
        Require all granted
    </Directory>

    SetEnv BRADYPUS_DEBUG 0
    # Nginx runs on this machine: read the client address it forwards
    SetEnv BRADYPUS_TRUSTED_PROXIES 127.0.0.1/32
    # Only while you create the first application, then remove it
    SetEnv BRADYPUS_ALLOW_NEW_APP 1
</VirtualHost>
```

### Nginx (the public site)

Do not write the rules by hand: generate the site configuration from the template
of the frontend image, `bdus-app/nginx.conf.template`.

```bash
cd /var/www/bradypus
API_PROXY_TARGET=http://127.0.0.1:8080 envsubst '${API_PROXY_TARGET}' < bdus-app/nginx.conf.template \
  | sed 's#root /usr/share/nginx/html;#root /var/www/bradypus/bdus-app/dist;#' \
  | sudo tee /etc/nginx/conf.d/bradypus.conf > /dev/null
sudo nginx -t && sudo systemctl reload nginx
```

Add `server_name` and HTTPS as for any site (see [Deploy](/guide/deploy/)). Run the
command again after an update, in case the template has changed.

## 5. Create the projects directory

```bash
mkdir bdus-api/projects
chmod 755 bdus-api/projects
```

Ensure the web server user (`www-data` on Debian/Ubuntu) has write access.

## 6. Open the application and create your first app

Navigate to your server URL and follow the [Create application](/guide/create-app/) guide.

## 7. Check that nothing is exposed

Both commands must print `404`. Replace `APP` with the name of the application
you have just created and `example.org` with your address:

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/projects/APP/config.json
```

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://example.org/projects/APP/config.json
```

Any other answer means the rules above are not in force: stop the site and fix the
configuration before going on.
