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

## Extension model

In Go, extending a framework means adding a package that the application imports and wires up in `main`. The framework does not discover extensions at runtime.

### A small module interface with optional capabilities

The framework defines one minimal interface. Extra abilities are separate interfaces that the framework detects by type assertion, the same pattern the standard library uses for `io.Writer` with `io.WriterTo` and `http.Flusher`:

```go
type Module interface {
    Name() string
}

// Optional capabilities: a module implements only what it needs.
type RouteProvider     interface { Routes(r Router) }
type MigrationProvider interface { Migrations() fs.FS }          // embed.FS of .sql files
type CommandProvider   interface { Commands() []*Command }
type Initializer       interface { Init(ctx context.Context, app *App) error }
type Runner            interface { Run(ctx context.Context) error } // workers, schedulers
type HealthChecker     interface { Health(ctx context.Context) error }
```

The framework checks each capability (`if rp, ok := m.(RouteProvider); ok { rp.Routes(router) }`). No reflection or string-keyed registry is involved.

### Explicit wiring, with dependencies passed through constructors

```go
func main() {
    cfg := config.MustLoad()
    db  := database.MustOpen(cfg.DB)

    usersMod    := users.New(db, users.Config{ /* ... */ })
    tenancyMod  := tenancy.New(db, tenancy.Config{Users: usersMod.Provider()})
    commerceMod := commerce.New(db, commerce.Config{Tenancy: tenancyMod})

    app := glueful.New(cfg, glueful.WithModules(usersMod, tenancyMod, commerceMod))
    if err := app.Run(signalContext()); err != nil {
        log.Fatal(err)
    }
}
```

- **No container.** A module's dependencies are constructor arguments, so a missing dependency is a compile error rather than a boot-time failure.
- **No priority constants.** A module cannot be constructed before the modules it depends on. Registration order then sets migration and initialization order.
- **Failures are contained.** `Init` returns an `error`, so the application either fails clearly at startup or decides to continue. One extension's failure does not silently stop the others from booting.

### Conventions

- **Contracts in a separate, stable module.** Shared interfaces such as `auth.UserProvider`, `mail.Sender`, `storage.Disk` and `queue.Dispatcher` live in a small module that rarely changes, as `glueful/contracts` does today. Extensions depend on contracts, not on each other's concrete types.
- **Standard Go types at the boundaries.** Middleware is `func(http.Handler) http.Handler`, handlers adapt to `http.Handler`, database access uses `*sql.DB` or a pgx pool, logging uses `*slog.Logger`, and lifecycle uses `context.Context`. Third-party Go libraries then work without adapters. `Runner`s run under `golang.org/x/sync/errgroup`, so one failing worker shuts the application down cleanly.
- **Typed configuration per module.** Each module takes its own `Config` struct or functional options, not keys read from a global configuration. Disabling a module means not registering it, which replaces the `capabilities.php` switchboard.
- **Typed events.** Generic subscription (`events.Subscribe(bus, func(ctx context.Context, e commerce.OrderPaid) error { ... })`) makes listeners type-checked, so renaming an event is a compile error rather than a silent no-op.
- **Go module versioning.** Extensions are ordinary Go modules with semver tags. A breaking change uses a `/v2` import path, so major versions can coexist during upgrades.
- **Avoid `init()` self-registration** (the `import _ "github.com/lib/pq"` pattern) except for database drivers. It hides configuration and ordering.

### Installing extensions

A Go application is a single compiled binary, and the `plugin` package is not practical to rely on, so extensions cannot be installed into a running application. The in-admin installer has no direct equivalent. The closest Go precedents generate the wiring and rebuild:

- **xcaddy** builds a custom Caddy binary from `--with <module>` flags.
- **The OpenTelemetry Collector Builder** reads a manifest of components, generates `components.go`, and builds.

For Glueful, a `glueful add <module>` command would run `go get`, regenerate a checked-in `modules_gen.go` that holds the explicit `WithModules(...)` list, and rebuild. The wiring stays visible and reviewable, and installation remains a single command.

### Mapping from Glueful PHP

| Glueful PHP | Go |
|---|---|
| `ServiceProvider::services()` | The module's `New(deps, Config)` constructor |
| `boot()` | `Init(ctx, app) error` |
| `loadRoutesFrom()` | `Routes(r Router)` |
| `extra.glueful.migrations` | `Migrations() fs.FS` using `embed` |
| Console commands | `Commands() []*Command` |
| Queue workers and scheduler | `Run(ctx) error` under errgroup |
| `glueful/contracts` | A separate Go module of small interfaces |
| Composer discovery and `capabilities.php` | An explicit list in `main`, or a generated `modules_gen.go` |
| In-admin installer | `glueful add`: `go get`, regenerate wiring, rebuild |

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
