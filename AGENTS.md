# AGENTS.md

## Cursor Cloud specific instructions

### Overview
This is the **WooCommerce** core plugin repository (v5.1.0-dev), a WordPress eCommerce plugin. It's a PHP/JS codebase using Composer (PHP deps) and npm (JS/build tooling).

### System Dependencies
The development environment requires:
- **Node.js v12** (per `.nvmrc`) via nvm, with npm 6.x
- **PHP 8.3** (or 7.x if available) with extensions: mbstring, xml, curl, zip, mysql, gd, intl, soap, bcmath
- **Composer** (latest v2)
- **MySQL 8.0** (or MariaDB)
- **Subversion** (svn) for installing the WordPress PHPUnit test suite
- **Apache2** with mod_rewrite for running WordPress locally
- **WP-CLI** (`/usr/local/bin/wp`) for WordPress admin tasks

### Running the Application
1. Start MySQL: `service mysql start`
2. Start Apache: `apachectl start`
3. WordPress is served at `http://localhost` with WooCommerce symlinked from `/workspace` into `/var/www/html/wp-content/plugins/woocommerce`
4. Admin login: `admin` / `admin`
5. wp-config.php uses `DB_HOST=127.0.0.1` (TCP) because the www-data user cannot access the MySQL socket

### Building Assets
- Load nvm first: `export NVM_DIR="$HOME/.nvm" && source "$NVM_DIR/nvm.sh" || true`
- Full build: `npx grunt` (compiles SCSS, minifies JS/CSS, generates RTL styles)
- Watch mode: `npm run build-watch`

### Linting
- **JS**: `npm run lint:js` (ESLint on `assets/js/`)
- **PHP**: `php bin/composer/phpcs/vendor/squizlabs/php_codesniffer/bin/phpcs -s -p <file>` (PHPCS with WooCommerce standards)
- **SCSS**: `npx stylelint assets/css/*.scss`
- Pre-commit hooks (husky/lint-staged) run PHP syntax check + PHPCS, stylelint for SCSS, ESLint for JS/TS

### Testing
- **PHPUnit**: WooCommerce 5.1 was designed for PHP 7.x + PHPUnit 7.x. On PHP 8.3, the bundled PHPUnit 6.5 and the WordPress test polyfills have compatibility issues with `WP_HTTP_TestCase::setUpBeforeClass()`. The WP test suite is installed at `/tmp/wordpress-tests-lib` (run `bash tests/bin/install.sh woocommerce_tests root '' localhost <wp-version> true` to reinstall).
- **JS tests**: `npx jest` for the E2E API tests in `tests/e2e/api/`
- **E2E tests**: Docker-based; see `tests/e2e/README.md`

### Important Gotchas
- The `npm install` script (`lerna bootstrap --hoist`) may not run automatically due to workspace directory checks. Run `npx lerna bootstrap --hoist` manually after `npm install`.
- The `composer install` post-install script runs `bin/package-update.sh` which may show a non-critical error about missing `wp-textdomain` module — this is safe to ignore.
- `config.platform.php` in `composer.json` is set to `7.0`, which blocks installing newer PHPUnit via Composer in the project. Use a separate directory (e.g., `/tmp`) to install PHPUnit 8/9 for running tests.
- PHP deprecation warnings are expected throughout the codebase on PHP 8.3 (dynamic properties, return types, `${var}` syntax). These are cosmetic — the code functions correctly.
- WordPress serves from `/var/www/html`; the WooCommerce plugin directory is a symlink to `/workspace`.
