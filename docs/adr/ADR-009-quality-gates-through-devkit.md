# ADR-009 — Quality Gates through KaririCode Devkit, with the Root Configs

**Status:** Accepted; amended 2026-12-02 (KaririCode Devkit 1.3.1)
**Date:** 2026-11-27

## Context

The 4.2 review ran PHPUnit and the analysers from `require-dev`, with a
Psalm baseline of accepted errors and an Infection config in two formats.
KaririCode Spec V4.3.3 §29.1 asks for style, PHPStan at level max, Psalm at
level 1 without a baseline, complexity budgets, tests, a mutation score of
at least 80 and a security check; §32 asks for a committed lock, an SBOM and
CI actions pinned by commit SHA. The ecosystem installs its toolchain with
KaririCode Devkit, whose kcode 1.2.1 runs a component's committed configs
when `devkit.php` sets `'root_configs' => true`.

## Decision

- No `require-dev`. `devkit.php` pins PHPUnit 11.5.56, PHPStan 2.3.7 with
  tomasvotruba/cognitive-complexity 1.2.0, Psalm 6.19.1, PHP-CS-Fixer
  3.95.27, Infection 0.35.5 and Eris 1.2.1 (property-based tests); kcode
  installs them into `.kcode/`.
- The configs live at the root (`phpstan.neon`, `psalm.xml`,
  `phpunit.xml.dist`, `infection.json5`, `.php-cs-fixer.dist.php`) and point
  into `.kcode/vendor/`. `kcode complexity` checks the §13 budgets,
  `kcode secret:scan` the tracked files, `kcode sbom` writes a
  CycloneDX 1.5 SBOM. The Psalm baseline is gone.
- `composer check` runs every gate in CI order; `composer security` audits
  the runtime lock and the toolchain lock.
- `composer.lock` is committed with the runtime only.
- CI installs kcode by version and SHA-256, runs the gates on PHP 8.4 with
  ext-pcntl and ext-posix (the signal tests need them), and the suites on
  PHP 8.5 with the lowest dependencies the constraints allow.

Amended 2026-12-02: the complexity check, the secret scan and the SBOM
run from KaririCode Devkit 1.3.1 (`kcode complexity`, `kcode secret:scan`,
`kcode sbom`), which ships them since 1.3.0. The copies in `tools/` are
gone, `tools/complexity-baseline.json` lists the accepted breaches, CI
pins kcode 1.3.1 by version and SHA-256, and the tool versions pinned in
`devkit.php` do not change.

## Consequences

- The same gates as kariricode/async-primitives, exception, router, http,
  sse, websocket and grpc, with the same commands.
- `composer install` alone does not bring the tools; contributors install
  kcode once (README, CONTRIBUTING).
- The signal tests run in the test process; they restore every handler they
  install.

## Alternatives Considered

- **Tools in `require-dev`.** Rejected: their dependencies would enter the
  component's lock and audit surface, and versions would drift between
  components.
- **kcode's generated configs.** Rejected: the committed configs are what
  the Spec and the conformance tests read.

## References

- KaririCode Spec V4.3.3 §13, §19.3, §29.1, §32.
- kariricode/async-primitives ADR-008 (the same move).
- https://cyclonedx.org/specification/overview/
