# LedgerDirect Tests

This directory contains starter Unit and lightweight Integration tests for the LedgerDirect Magento 2 module.

Structure:
- tests/phpunit.xml.dist – local PHPUnit configuration for this module
- tests/bootstrap.php – minimal bootstrap that loads Magento's Composer autoloader from src/vendor
- tests/Unit/** – pure PHPUnit unit tests (no Magento application context). The service tests run the
  real `hardcastle/ledger-direct-core` services and stub only the edges this module owns: HTTP
  (`tests/Mock/Http/StubHttpClient.php`), the transaction repository port and Magento's repositories.
- tests/Mock/** – hand-written test doubles shared between tests
- tests/Database/** – the core's refund repository contract against a real MySQL or MariaDB through
  Magento's own adapter; each test creates and drops a table of its own. Skipped only when
  `LD_TEST_DB_HOST` is absent or empty. Once it is set, `LD_TEST_DB_NAME`, `LD_TEST_DB_USER` and
  `LD_TEST_DB_PASSWORD` must name an empty database to use: an incomplete or wrong configuration is
  an error, not a skip. Run with `--testsuite "LedgerDirect Database Tests"`.
- tests/Integration/** – smoke/integration tests that rely on Magento framework being present; tests will skip if not available

Running tests
1) Ensure Composer dependencies are installed in the Magento project under `src/`:

```
cd src
composer install
```

2) Run the tests from the module's `tests` directory:

```
cd app/code/Hardcastle/LedgerDirect/tests
../../../vendor/bin/phpunit -c phpunit.xml.dist
```

Notes
- Unit tests do not require a Magento database or application context.
- Integration tests included here are minimal and will `markTestSkipped` if Magento classes are not present. For full Magento integration testing (with DB), use Magento's official `dev/tests/integration` harness and provide an `install-config-mysql.php`.
- Expand tests by adding more cases under `tests/Unit` and `tests/Integration`. Keep constructor contracts simple to ease mocking.

## CI

`.github/workflows/ci.yml` runs these jobs on every push/PR:
- `lint` – `php -l` across all module sources.
- `coding-standard` – `phpcs --standard=Magento2` via `magento/magento-coding-standard`, which is public on packagist.org and needs no credentials.
- `unit-tests` – builds a real Magento 2.4.7 and 2.4.8 project (for real framework/interface classes to mock against) and runs this module's PHPUnit suite inside it. Magento Open Source comes from Mage-OS's public mirror (https://mirror.mage-os.org/), which needs no access keys, so pull requests from forks run the suite too. Composer's package cache is kept between runs.

`database-tests` runs `tests/Database` on Magento 2.4.7, 2.4.8 and 2.4.9 against a MariaDB 11.4 service container.

A further job, `unit-tests-adobe`, runs the same suite against `repo.magento.com` itself — weekly and on demand (`workflow_dispatch`), never on pull requests — so a gap in the mirror shows up. Only that job needs the `MAGENTO_COMPOSER_AUTH` repository secret with a free Magento Marketplace account's access keys, in the JSON form Composer expects:

```json
{"http-basic":{"repo.magento.com":{"username":"<public key>","password":"<private key>"}}}
```

Get the keys from marketplace.magento.com → My Profile → Access Keys, then add the secret under the repo's Settings → Secrets and variables → Actions. Without it, `unit-tests-adobe` logs a warning and skips; nothing else depends on it.
