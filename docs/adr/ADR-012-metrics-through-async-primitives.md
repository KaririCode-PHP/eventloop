# ADR-012 — Metrics through kariricode/async-primitives

**Status:** Accepted
**Date:** 2026-11-27

## Context

A worker needs to report how many timers, streams and signals its loop
watches. kariricode/async-primitives (released 4.1.0) owns the in-process
metrics port of the async stack, `MetricsCollector`, with an in-memory
collector. It sits below this package in the dependency graph and does not
depend on it, so depending on it creates no cycle.

## Decision

- `LoopMetricsBridge` decorates any `EventLoop` and writes three gauges
  (`eventloop.timer.active`, `eventloop.stream.active`,
  `eventloop.signal.active`) and two counters (`eventloop.callback.registered`,
  `eventloop.run.started`) to a `MetricsCollector`.
- kariricode/async-primitives `^4.1` is a runtime requirement, imported only
  by the `Integration` namespace; the loop itself does not use it.

## Consequences

- One more package in every install: 42 types, whose own requirements
  (kariricode/contract, kariricode/exception, psr/clock) add only psr/clock
  to what this package already needs.
- The gauges are exact only when every registration and cancellation goes
  through the bridge; a stream callback the inner loop cancels on its own
  stays counted until `cancel()` goes through the bridge.

## Alternatives Considered

- **A metrics interface of our own.** Rejected: a second port for the same
  job, and every application would wire both.
- **async-primitives under `suggest`.** Rejected: `LoopMetricsBridge` would
  then reference interfaces that may not exist, which static analysis and
  autoloading both reject.

## References

- kariricode/async-primitives ADR-003 (position in the dependency graph).
- Prometheus, "Metric and label naming".
- https://prometheus.io/docs/practices/naming/
