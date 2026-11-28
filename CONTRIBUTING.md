# Contributing

## Changes

`main` is protected. Work on a branch and open a pull request; it can be merged once the `check` CI job passes. That covers `composer validate`, a syntax check, PSR-12 and the tests on PHP 8.3 and 8.4.

## Tests

The tests are integration tests. `scripts/test.sh` builds a throwaway Silverstripe project with CMS, Elemental and UserForms, then runs them in it. It needs PHP 8.3+, Composer and a MariaDB or MySQL server:

```sh
DB_SERVER=127.0.0.1 DB_USER=root DB_PASSWORD=root bash scripts/test.sh
```

Set `HOST_DIR` to keep the project between runs. Extra arguments go to PHPUnit, e.g. `--filter PruneJobTest`.

## Coding standard

PSR-12, checked with [PHP_CodeSniffer](https://github.com/PHPCSStandards/PHP_CodeSniffer):

```sh
composer global require 'squizlabs/php_codesniffer:^3'
phpcs    # uses phpcs.xml.dist
```

## Releases

Versions follow [semantic versioning](https://semver.org/). Tag a commit on `main` (`v1.2.3`) and publish a GitHub release describing the changes.
