# Capell site

Laravel app with Capell installed from `capell-app/*` packages. You own `app/`, `config/`, `resources/`, `routes/`, `database/`, `tests/`. Never edit `vendor/`; extend Capell through its registries, makers and packages.

- Not installed: `php artisan capell:install`. Without a terminal pass every value; check flags with `--help`, e.g. `php artisan capell:install --no-interaction --site-name="My site" --admin-email=admin@example.com --url=http://localhost:8000`. The admin gets a generated password and a one-time sign-in link.
- `php artisan capell:doctor` shows what needs attention. Read the Capell skills Boost installed; rerun `php artisan boost:install` after adding or removing a Capell package.

Build the reusable way, in this order, never one-off HTML:
1. Content: SiteSpec file. `capell:site-spec-import <file> --diff` previews; without `--diff` applies. `capell:site-spec-export` exports.
2. Look: theme. `capell:make:theme <key> --local`, then `capell:themes:validate`.
3. Sections: Layout Builder widgets and Block Library blocks in `/admin`.
4. Behaviour: `capell:make --list`; own packages under `packages/` (`capell:make:extension`).
5. Marketplace: `composer require capell-app/<package>`, then `capell:extension-install capell-app/<package>`.

Docs: https://docs.capell.app/llms.txt. Checks: `php artisan test`; `vendor/bin/pint`.
