# Running Tidkula UI on a server

In this guide, the application is in the directory `/srv/tidkula-ui`, and its address is `https://index.example/`. Replace both with the actual directory and address. The [README](../README.md#requirements) lists what the server needs.

Run all commands as the user that also runs PHP in the web server, because both write to the database. A setup with [separate users](#separate-users) is described below.

## Installation

```sh
git clone --branch v0.0.1 https://github.com/momentful-io/tidkula-ui.git /srv/tidkula-ui
cd /srv/tidkula-ui
composer install --no-dev --optimize-autoloader
cp -r config/local.dist config/local
install -d -m 700 var
(
    umask 077
    printf 'APP_ENV=prod\nAPP_DEBUG=0\nAPP_SECRET=%s\n' "$(php -r 'echo bin2hex(random_bytes(32));')" > .env.local
)
```

Everything that belongs to this installation is now in the directory `config/local/` and in the file `.env.local`. Git ignores both, so updating Tidkula UI causes no conflicts.

Only the owner can read `var/` and `.env.local`. `.env.local` contains `APP_SECRET`, a random value of 64 characters. In production, Tidkula UI does not start with a secret shorter than 32 characters. A new secret only invalidates open links to further pages of search results.

### Separate users

On a server where this is possible, the code belongs to a different user than PHP. This user runs Git and Composer. PHP can read the code and `config/local/`, but can only write to `var/`, which contains the database, the cache and the logs. Only PHP can read `var/`. For example, if PHP runs as `www-data`:

```sh
sudo install -d -m 700 -o www-data -g www-data var
sudo chown -R www-data:www-data var
sudo chgrp www-data .env.local
chmod 640 .env.local
```

Everything that uses `var/` then runs as `www-data`: the commands of `bin/console`, cron, backup and restore. For example:

```sh
sudo -u www-data php bin/console cache:clear
```

## Publishers and imprint

Edit the two files in `config/local/`:

- `settings.yaml` contains the publishers whose content the application shows. Publishers offer their content according to the [DATE protocol](https://momentful.io/date/). For each of them, enter the address of its service descriptor and the `id` that is given there. Both are chosen by the publisher. Tidkula only accepts the descriptor and the content of a publisher if they belong to this `id`:

  ```yaml
  tidkula_core:
      sources:
          - descriptor: https://publisher.example/date/service
            publisher: https://publisher.example/date
  ```

- `imprint.html` contains the imprint and the privacy notice.

Then create the database, and read the feeds of the publishers:

```sh
php bin/console cache:clear
php bin/console tidkula:setup https://index.example/date
php bin/console tidkula:source:load
php bin/console tidkula:sync
```

Under the address of the website followed by `/date`, Tidkula UI offers the service descriptor and search of the index according to the DATE protocol, for example `https://index.example/date/service`. `tidkula:setup` stores this address, because other applications identify the index by it. To change it later, create the database again. `tidkula:status` shows whether all publishers could be reached.

## Web server

Set up HTTPS for the domain of the index, for example `index.example`, and make `/srv/tidkula-ui/public` its root directory. No other directory may be accessible from the web.

The addresses of most pages, such as `/search/`, do not belong to a file. The web server has to pass them to `index.php`.

Add the host name of the index to `.env.local`, for example `SYMFONY_TRUSTED_HOSTS='^index\.example$'`. Tidkula UI then rejects requests for other host names. Behind a reverse proxy, also add its address as `SYMFONY_TRUSTED_PROXIES`, so that Tidkula UI recognizes HTTPS requests.

Tidkula UI sends a content security policy and the headers `X-Content-Type-Options: nosniff` and `Referrer-Policy: no-referrer` with every response, and over HTTPS also `Strict-Transport-Security`. The policy and the duration of HSTS are [settings](#all-settings).

### Apache

There is a template for the file `.htaccess`:

```sh
cp public/.htaccess.dist public/.htaccess
```

If Apache ignores this file, allow it in the configuration of the website with `AllowOverride All`.

### nginx

Adapt the address, the directory and the path to PHP. The example limits each client to five requests per second to PHP, with bursts of up to 20 requests. Further requests receive status 429, with the headers that DATE requires:

```nginx
limit_req_zone $binary_remote_addr zone=tidkula:10m rate=5r/s;

server {
    server_name index.example;
    root /srv/tidkula-ui/public;

    location / {
        try_files $uri /index.php$is_args$args;
    }

    location ~ ^/index\.php(/|$) {
        limit_req zone=tidkula burst=20 nodelay;
        limit_req_status 429;
        error_page 429 @rate_limited;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT $realpath_root;
        internal;
    }

    location @rate_limited {
        default_type application/problem+json;
        add_header Access-Control-Allow-Origin * always;
        add_header Access-Control-Expose-Headers "Link, Retry-After" always;
        add_header Cache-Control no-store always;
        add_header Retry-After 10 always;
        return 429 '{"type":"https://momentful.io/date/problems/rate-limited","status":429}';
    }

    location ~ \.php$ {
        return 404;
    }
}
```

For other web servers, see the [Symfony documentation](https://symfony.com/doc/current/setup/web_server_configuration.html).

### Load

Limit the number of PHP processes as well, for example with `pm.max_children` in the PHP-FPM pool, to what the memory of the server allows. The work budget of a search (`search.work_budget`) counts only the rows that the search checks in detail. It does not limit all the work of the database, nor the number of simultaneous requests.

## Adding and removing publishers

Publishers can be added and removed while the application is running.

To add a publisher, enter it in `config/local/settings.yaml`, and run:

```sh
php bin/console cache:clear
php bin/console tidkula:source:load
php bin/console tidkula:sync
```

Existing publishers are not affected.

To remove a publisher, delete it from `config/local/settings.yaml`. Then find its number in the output of `tidkula:status`, for example `"id": 2`, and remove it together with its content:

```sh
php bin/console cache:clear
php bin/console tidkula:status
php bin/console tidkula:source:remove 2
```

## Regular tasks

Let cron read the feeds of all publishers (`tidkula:sync`) and delete the data of expired entries (`tidkula:maintenance`). Each run does a limited amount of work, and the next one continues. `flock -n` skips a run while the previous one is still running:

```cron
*/5 * * * * cd /srv/tidkula-ui && flock -n var/tasks.lock sh -c 'php bin/console tidkula:sync >> var/sync.log 2>&1; php bin/console tidkula:maintenance >> var/maintenance.log 2>&1'
```

Maintenance also runs if the sync fails. Both commands write the time in UTC on each line of their output. Rotate the logs regularly, for example with logrotate.

## Backup

Save `config/local/`, `.env.local` and the database. The backup contains `APP_SECRET` and has to stay private. Do not copy the database while it is in use; SQLite has a command for this:

```sh
sqlite3 var/tidkula.sqlite ".backup '/srv/backups/tidkula.sqlite'"
```

To restore it, stop the web server and cron first:

```sh
cp /srv/backups/tidkula.sqlite var/tidkula.sqlite
rm -f var/tidkula.sqlite-wal var/tidkula.sqlite-shm
php bin/console tidkula:setup https://index.example/date --rotate-feed
php bin/console tidkula:sync
```

Run `tidkula:sync` until `tidkula:status` shows a new completed sync (`last_success_at`) for every publisher. Only then start the web server and cron again. Until then, the index may show content that publishers have withdrawn since the backup.

`--rotate-feed` is important if others read the feed of the index. It gives the feed a new address, so that they start again from the beginning. Otherwise, they would miss changes.

## Update

Make a backup first. Then switch to the new version, for example `v0.0.2`:

```sh
git fetch --tags
git checkout v0.0.2
composer install --no-dev --optimize-autoloader
php bin/console cache:clear
```

A new 0.0.x release may need a new database. In this case, stop the web server and cron, delete `var/tidkula.sqlite`, and run `tidkula:setup`, `tidkula:source:load` and `tidkula:sync` again.

## All settings

After a change in `config/local/settings.yaml`, run `php bin/console cache:clear`.

| Setting under `tidkula_ui` | Default | Meaning |
|---|---|---|
| `timezone` | `UTC` | The time zone in which a day begins and ends |
| `hide_past`, `past_after_days` | `true`, `1` | Whether lists hide past events, and after how many days |
| `search_per_page`, `search_max_pages` | `20`, `50` | Search results per page, and number of pages |
| `list_per_page`, `list_max_pages` | `100`, `100` | Entries per page of a list, and number of pages |
| `publisher_entries` | `50` | Entries on the page of a publisher |
| `description_length` | `160` | Length of the descriptions in search results |
| `imprint_file` | `config/local/imprint.html` | The absolute path of the file with the imprint |
| `content_security_policy` | `default-src 'self'; script-src 'self'; style-src 'self'; font-src 'self'; img-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'` | The `Content-Security-Policy` header. Extend it if the imprint loads images or other content from other addresses. |
| `hsts_max_age_seconds` | `31536000` | How long browsers use only HTTPS for the website, in seconds. `0` omits the header, for example if the web server already sends it. |
| `categories` | five categories | The categories for browsing and searching; see `config/packages/tidkula_ui.yaml` |

The settings under `tidkula_core` are explained in the [documentation of Tidkula Core](https://github.com/momentful-io/tidkula-core/blob/main/docs/index.md#settings).

| Variable in `.env.local` | Default | Meaning |
|---|---|---|
| `APP_SECRET` | | A random value that nobody else knows, with at least 32 characters |
| `SYMFONY_TRUSTED_HOSTS` | none | The host names of the index as a regular expression, for example `'^index\.example$'` |
| `SYMFONY_TRUSTED_PROXIES` | none | The addresses of reverse proxies, for example `127.0.0.1` |
| `TIDKULA_SOURCE_URL` | The repository of Tidkula UI | The address of the source code, to which every page links. The license requires a modified version to offer its source code to its visitors; enter the address of that source code here. |
| `TIDKULA_DATABASE_PATH` | `var/tidkula.sqlite` | The absolute path of the database |

## Privacy notice

For the privacy notice in `config/local/imprint.html`: Tidkula UI sets no cookies and stores nothing about visitors. The chosen theme is stored only in the browser. Search terms are part of the page address, so they appear in the browser history and in the access log of the web server. The logs of Tidkula UI contain no page addresses or search terms.
