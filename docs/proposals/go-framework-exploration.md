# Proposal: Exploring a Go Version of Glueful

**Status:** Exploratory recommendation
**Date:** 2026-12-03

A Go version of Glueful is worth exploring as a Go-native sibling with a deliberately smaller initial scope. Glueful already contains substantial framework design knowledge that can carry across: API contracts, validation behavior, authentication boundaries, extension lifecycle, and developer tooling.

The strongest opportunity is **bringing Glueful's integrated API development experience to Go**. Speed would be a useful outcome to measure, but the coherent developer experience is the more compelling product.

## Why Go fits

- **API servers and workers:** Go's concurrency model suits handling requests and background work.
- **Typed API contracts:** Glueful's existing [request DTO design](../REQUEST_DTOS.md) provides a strong foundation for typed handlers, validation, and OpenAPI generation.
- **Shared infrastructure:** Go's `sql.DB` already manages a connection pool and supports concurrent use, reducing some infrastructure the framework would need to build. See [Managing connections](https://go.dev/doc/database/manage-connections).

## Architectural direction

Several existing features should be reconsidered for Go:

| Glueful PHP feature | Suggested Go direction |
|---|---|
| Container and service providers | Explicit constructor injection and application assembly |
| Attribute-driven controller dispatch | Typed handler registration with explicit operation metadata |
| Request/response DTOs | Structs, typed handler adapters, and shared validation/schema metadata |
| Active Record ORM | Start with a database integration; defer a custom ORM |
| Composer-discovered extensions | Go packages registered explicitly during application construction |

That redesign matters. Go's own guidance emphasizes that effective Go programs need to follow the language's idioms rather than translate another language's architecture directly. See [Effective Go](https://go.dev/doc/effective_go).

## Request isolation

The biggest technical change would be request isolation. The current request lifecycle hooks in [`src/Framework.php`](../../src/Framework.php) reset authentication and request caches between requests. A Go server handling overlapping requests needs those values owned by each request from the outset.

Application services can be shared where safe; current-user state and request caches need explicit isolation.

## Maintenance and performance considerations

The biggest project risk is maintaining two ecosystems. Glueful already spans authentication, databases, queues, storage, permissions, notifications, extensions, and considerable CLI tooling. Full feature parity would create a substantial second maintenance commitment.

Go also would not automatically improve a workload dominated by database queries or external services. Performance gains should be established through equivalent application workloads.

## First milestone

Build **one complete, database-backed API application**, supported by:

1. Configuration, startup, and graceful shutdown.
2. Routing and middleware compatible with standard Go HTTP handlers.
3. Typed input/output, validation, consistent errors, and OpenAPI.
4. One authentication mechanism and one database integration.
5. A small CLI that scaffolds that application.

Use that application to evaluate development effort, deployment, memory use, throughput, and tail latency against equivalent PHP behavior. Keep the API contract comparable so the comparison is meaningful.

## Recommendation

Proceed with a focused prototype. Commit to a broader framework once it demonstrates that Glueful's conventions make building a real Go application appreciably easier.

The existing framework design is a substantial head start; a focused implementation would reveal which parts translate best.
