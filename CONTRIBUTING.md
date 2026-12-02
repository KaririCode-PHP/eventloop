# Contributing

## Gates

```bash
composer install     # from composer.lock: kariricode/contract, kariricode/exception, kariricode/async-primitives, psr/clock
kcode init           # install the toolchain pinned in devkit.php into .kcode/
composer check       # cs-check, phpstan (max), psalm (1), complexity, the suites, mutation
composer security    # audit of the runtime and the toolchain, secret scan
composer sbom        # CycloneDX 1.5 SBOM
```

[KaririCode Devkit](https://github.com/KaririCode-PHP/devkit) (`kcode`) installs the tools and runs this repository's configs (ADR-009). Install 1.3.1 and check it against its published SHA-256. Mutation testing needs pcov or Xdebug; the signal tests need ext-pcntl and ext-posix, and are skipped without them.

## Code rules (KaririCode Spec V4.3.3)

- **Files.** `declare(strict_types=1)`, one type per file, PSR-4, PER Coding Style.
- **Type docblocks.** Each states the domain role, its preconditions, thread-safety and side effects, a usage example, references and an `@see` link (§17). The conformance suite checks the markers, that every example parses, and that a type an ADR discusses cites it.
- **Prohibited.** Zero-argument `get*()` methods, `set*()` methods, `toArray()`/`fromArray()`, magic methods, static state, bare `object` parameters, error suppression with `@`, and imports from outside this package, kariricode/contract and kariricode/exception — kariricode/async-primitives only in `Integration/` (ADR-012).
- **Time.** Timers read the monotonic clock (`hrtime()`, through `TimerScheduler::now()`); nothing reads the wall clock.
- **Signals.** Code that installs a handler restores what was there; tests do the same, and close every stream they open.
- **Complexity.** Cyclomatic ≤ 10, cognitive ≤ 15, nesting ≤ 3, parameters ≤ 4 (§13). `tools/complexity-baseline.json` lists accepted breaches with their reasons; it is empty and may only stay so.
- **Exceptions.** A failure is a final class in a kariricode/contract family, built by a named constructor with an `EventLoopCode` case (ADR-008). Messages are fixed text; ids and reasons go through `quote()`. A new code takes the next free number in its module's range.
- **Tests.** Every bug fix ships with a test that fails without it. Properties run on Eris (`ERIS_SEED` reproduces a run).

## Decisions and releases

- **ADRs** go in `docs/adr/` with Status, Date, and the sections Context, Decision, Consequences, Alternatives Considered and References, in that order.
- **Commits** follow Conventional Commits.
- **Releases** follow Semantic Versioning. Tags should be signed (`git tag -s`); releases created from the GitHub UI are not, for now.
