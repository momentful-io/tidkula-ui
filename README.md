<p align="center">
  <a href="https://tidkula.org/">
    <img src="public/favicon.svg" alt="Tidkula logo" width="64">
  </a>
</p>

# Tidkula UI

[![CI](https://github.com/momentful-io/tidkula-ui/actions/workflows/ci.yml/badge.svg)](https://github.com/momentful-io/tidkula-ui/actions/workflows/ci.yml)
[![Latest version](https://img.shields.io/github/v/tag/momentful-io/tidkula-ui)](https://github.com/momentful-io/tidkula-ui/tags)
[![PHP version](https://img.shields.io/badge/PHP-%3E%3D8.3-777bb4)](#requirements)
[![License: AGPL-3.0-only](https://img.shields.io/badge/license-AGPL--3.0--only-blue)](LICENSE)

Tidkula UI is a web application for finding public temporal content, like calendars, events and schedules. Visitors can search, filter by date, place or publisher, and browse. For the details, they follow a link to the original website.

The application is based on [Tidkula Core](https://github.com/momentful-io/tidkula-core). Both are part of [Momentful I/O](https://momentful.io/mission/), an open-source initiative that builds open infrastructure for temporal content. A public instance runs at [app.tidkula.org](https://app.tidkula.org/).

> [!WARNING]
> **Experimental alpha.** Settings and the database can change in any 0.0.x release, and there is no upgrade path between these releases. Production use is not recommended yet.

## Requirements

- PHP 8.3 or later with the extensions `intl`, `mbstring` and `pdo_sqlite`
- SQLite with FTS5 and its trigram tokenizer, on a local disk
- Composer

## Try it out

```sh
git clone --branch v0.0.1 https://github.com/momentful-io/tidkula-ui.git
cd tidkula-ui
composer install
php bin/console tidkula:setup https://index.example/date
php bin/console tidkula:dev:fixtures
php -S 127.0.0.1:8080 -t public
```

Then open <http://127.0.0.1:8080/> and search for “festival”. The fictional sample is set at Olympus Mons Arts Dome on Mars, with events in the coming weeks and months. To bring the dates up to date later, run `tidkula:dev:fixtures` again.

To run the application on a server, follow the guide [Running Tidkula UI on a server](docs/production.md).

## Status

Version 0.0.1 is meant for trying out. A new installation has no publishers, so it starts without any content.

## Translating

The interface is in English. To add another language, for example Swedish:

1. Copy `translations/messages.en.yaml` to `translations/messages.sv.yaml` and translate the texts.
2. Add `sv` to `enabled_locales` in `config/packages/framework.yaml`.

Visitors then see the interface in the language that their browser asks for.

## Contributing

Bug reports and pull requests are welcome. Please read the [contributing guide](https://github.com/momentful-io/.github/blob/main/CONTRIBUTING.md) and the [code of conduct](https://github.com/momentful-io/.github/blob/main/CODE_OF_CONDUCT.md).

Before opening a pull request, please run the tests and checks:

```sh
composer test
composer analyse
composer format:check
php bin/console lint:twig templates
```

The pages are in `src/Controller/` and `templates/`. The sample data is in `dev/sample-data.json`; its days count from today. The application has no database code of its own; it uses the PHP interfaces of Tidkula Core.

## Security

Please report vulnerabilities privately, as described in the [security policy](https://github.com/momentful-io/.github/blob/main/SECURITY.md).

## License

Copyright © 2026 Yoveno GmbH and contributors.

Tidkula UI is free software under the [GNU Affero General Public License 3.0](LICENSE). Fonts and icons have other licenses, which are listed in [NOTICE.md](NOTICE.md). The software license does not cover the Tidkula name and logo; see [BRANDING.md](BRANDING.md).
