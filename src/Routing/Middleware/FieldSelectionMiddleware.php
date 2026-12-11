<?php

declare(strict_types=1);

namespace Glueful\Routing\Middleware;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Routing\RouteMiddleware;
use Glueful\Support\FieldSelection\Parsers\GraphQLProjectionParser;
use Glueful\Support\FieldSelection\Parsers\RestProjectionParser;
use Glueful\Support\FieldSelection\{FieldSelector, FieldTree, Projector, FieldNode, ResponseFieldContract};
use Glueful\Support\FieldSelection\Exceptions\InvalidFieldSelectionException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Glueful\Support\SensitiveParamRedactor;

final class FieldSelectionMiddleware implements RouteMiddleware
{
    private ?ApplicationContext $context;

    public function __construct(
        private readonly Projector $projector,
        ?ApplicationContext $context = null
    ) {
        $this->context = $context;
    }

    /**
     * Options supported via route metadata or config:
     * - strict (bool)
     * - whitelistKey (string) or allowed (string[])
     * - maxDepth, maxFields, maxItems (ints)
     * - useAdvancedPatterns (bool): treat `allowed` as AdvancedWhitelistMatcher patterns
     */
    public function handle(Request $request, callable $next, mixed ...$params): mixed
    {
        try {
            // Fast path: no params?bypass
            $fields = $request->query->get('fields');
            $expand = $request->query->get('expand');
            if ($fields === null && $expand === null) {
                return $next($request);
            }

            // Global switch: api.field_selection.enabled = false leaves responses unprojected.
            if (MiddlewareParams::bool($this->getConfig('api.field_selection.enabled', true)) === false) {
                return $next($request);
            }

            // Parse both syntaxes:
            $tree = $this->parseCombined((string)$fields, (string)$expand);

            // Read per-route hints (set by attributes or router metadata; fall back to config)
            $route = $request->attributes->get('_route'); // depends on Glueful's request setup
            $routeFieldsConfig = [];

            // Get fields config from Route object if available
            if ($route instanceof \Glueful\Routing\Route) {
                $fieldsConfig = $route->getFieldsConfig();
                if ($fieldsConfig !== null) {
                    $routeFieldsConfig = $fieldsConfig;
                }
            } elseif (\is_array($route)) {
                // Legacy array-based route config
                $routeFieldsConfig = $route['fields'] ?? [];
            }

            $opts = \array_merge($this->defaults(), $routeFieldsConfig);

            $selector = new FieldSelector(
                tree: $tree,
                strict: (bool)($opts['strict'] ?? false),
                maxDepth: (int)($opts['maxDepth'] ?? 6),
                maxFields: (int)($opts['maxFields'] ?? 200),
                maxItems: (int)($opts['maxItems'] ?? 1000),
            );

            // Refuse a selection over the limits (or, strict with a literal whitelist, naming an
            // unknown field) BEFORE the handler: checked on its response, a POST committed and
            // then answered 400. Advanced whitelist patterns can depend on the data, so they are
            // still applied after; the limits are checked here for them too.
            $literal = !(bool)($opts['useAdvancedPatterns'] ?? false);
            $this->projector->validate(
                $selector,
                $literal && \is_array($opts['allowed'] ?? null) ? $opts['allowed'] : null,
                $literal && \is_string($opts['whitelistKey'] ?? null) ? $opts['whitelistKey'] : null
            );

            // In strict mode, a handler declaring a ResponseData return type is a field contract:
            // a path the DTO does not have is refused here, at any depth, before the handler.
            if ($selector->strict && $route instanceof \Glueful\Routing\Route) {
                $contract = ResponseFieldContract::forHandler($route->getHandler());
                $unknown = $contract?->unknownPaths($tree) ?? [];
                if ($contract !== null && $unknown !== []) {
                    throw InvalidFieldSelectionException::unknownFields($unknown, $contract->fieldNames());
                }
            }

            // Stash for controllers/expanders DI
            $request->attributes->set(FieldSelector::class, $selector);

            // Continue pipeline
            $response = $next($request);

            // Only project JSON-ish responses we control; skip binaries/streams, etc.
            if (!$response instanceof Response) {
                /** @var Response */
                return $response;
            }
            $ctype = $response->headers->get('Content-Type', '') ?? '';
            if (!str_contains($ctype, 'application/json')) {
                return $response;
            }

            // Decode, project, re-encode
            $payload = json_decode((string)$response->getContent(), true);
            if ($payload === null) {
                return $response;
            }

            $allowed = \is_array($opts['allowed'] ?? null) ? $opts['allowed'] : null;
            $key     = \is_string($opts['whitelistKey'] ?? null) ? $opts['whitelistKey'] : null;

            // Build comprehensive context for expanders
            $context = $this->buildContext($request, $payload);

            // A Glueful envelope ({success, message, data, ...pagination}) is projected inside
            // `data` only, so the envelope and pagination keys survive. Any other JSON payload is
            // projected as a whole, as before.
            $isEnvelope = self::isEnvelope($payload);
            $target = $isEnvelope ? $payload['data'] : $payload;

            if ($isEnvelope && !\is_array($target)) {
                // Nothing to select from a scalar or null `data`.
                return $response;
            }

            if ($allowed !== null && (bool)($opts['useAdvancedPatterns'] ?? false)) {
                // Advanced patterns (wildcards, "-exclusions", "field:if(cond)") are not literal
                // field names: filter the tree with the matcher, then project without a literal list.
                $selector = $this->applyAdvancedPatterns($selector, $allowed, $context, $target);
                $allowed = null;
                $key = null;
            }

            $projected = $this->projector->project($target, $selector, $allowed, $key, $context);
            if ($isEnvelope) {
                $payload['data'] = $projected;
                $projected = $payload;
            }
            if ($response instanceof JsonResponse) {
                // Encode with the response's own options, so a selected response reads as the
                // whole one does: plain json_encode() escaped `/` and non-ASCII characters.
                $response->setData($projected);
            } else {
                $response->setContent((string)json_encode($projected));
            }

            // Optional debug header (guarded)
            if ($request->query->getBoolean('fields_debug')) {
                $encodedTree = json_encode($this->previewTree($tree));
                $treePreview = substr($encodedTree !== false ? $encodedTree : '{}', 0, 1024);
                $response->headers->set('X-Fields-Tree', $treePreview);
            }

            return $response;
        } catch (InvalidFieldSelectionException $e) {
            return $e->toResponse();
        }
    }

    /**
     * Filter the requested tree through AdvancedWhitelistMatcher patterns. Comma-joined entries
     * (e.g. '*,-password') are split into individual patterns. In strict mode a requested root
     * that the patterns reject is an error, mirroring the literal-whitelist strict check.
     *
     * @param array<mixed> $patterns
     * @param array<string,mixed> $context
     */
    private function applyAdvancedPatterns(
        FieldSelector $selector,
        array $patterns,
        array $context,
        mixed $payload
    ): FieldSelector {
        $whitelist = [];
        foreach ($patterns as $entry) {
            if (!\is_string($entry)) {
                continue;
            }
            foreach (explode(',', $entry) as $pattern) {
                $pattern = trim($pattern);
                if ($pattern !== '') {
                    $whitelist[] = $pattern;
                }
            }
        }

        // Conditions such as if(owner)/if(public) evaluate against a single record's data.
        $data = \is_array($payload) && !array_is_list($payload) ? $payload : [];
        $filtered = $selector->tree->applyAdvancedWhitelist($whitelist, $context, $data);
        // `*` has been expanded into the paths the patterns allow. Left in the tree, the projector
        // would read it as "every field" and get around the patterns (`*,-password`).
        if ($filtered->has('*')) {
            $roots = $filtered->roots();
            unset($roots['*']);
            $filtered = FieldTree::fromRoots($roots);
        }

        if ($selector->strict) {
            $rejected = array_values(array_filter(
                array_diff(array_keys($selector->tree->roots()), array_keys($filtered->roots())),
                static fn($name): bool => $name !== '*'
            ));
            if ($rejected !== []) {
                throw InvalidFieldSelectionException::unknownFields($rejected, $whitelist);
            }
        }

        return new FieldSelector(
            tree: $filtered,
            strict: $selector->strict,
            maxDepth: $selector->maxDepth,
            maxFields: $selector->maxFields,
            maxItems: $selector->maxItems,
        );
    }

    /**
     * Whether a decoded payload is the standard Glueful response envelope.
     */
    private static function isEnvelope(mixed $payload): bool
    {
        return \is_array($payload)
            && !array_is_list($payload)
            && \is_bool($payload['success'] ?? null)
            && \array_key_exists('data', $payload);
    }

    private function parseCombined(?string $fields, ?string $expand): FieldTree
    {
        // If it "looks" GraphQL-ish (has '(' and ')'), prefer GraphQL parser
        if ($fields !== null && $fields !== '' && str_contains($fields, '(')) {
            return (new GraphQLProjectionParser())->parse($fields);
        }
        // Else merge REST fields + expand
        return (new RestProjectionParser())->parse($fields, $expand);
    }

    /** @return array<string,mixed> */
    private function defaults(): array
    {
        // Pull from config('api.field_selection') with fallbacks
        $cfg = (array) $this->getConfig('api.field_selection', []);
        return array_merge([
            'strict' => false,
            'maxDepth' => 6,
            'maxFields' => 200,
            'maxItems' => 1000,
            'whitelistKey' => null,
            'allowed' => null,
        ], $cfg);
    }

    private function getConfig(string $key, mixed $default = null): mixed
    {
        if ($this->context === null) {
            return $default;
        }

        return config($this->context, $key, $default);
    }

    /**
     * Build comprehensive context for expanders
     *
     * @param array<string,mixed>|null $payload
     * @return array<string,mixed>
     */
    private function buildContext(Request $request, ?array $payload): array
    {
        $context = [
            'route' => $request->attributes->get('_route'),
            'route_params' => $request->attributes->get('_route_params', []),
            'user' => $request->attributes->get('user'),
            'request_id' => $request->headers->get('X-Request-Id'),
            'method' => $request->getMethod(),
            'uri' => SensitiveParamRedactor::sanitizeUrl($request->getRequestUri(), $request->getBaseUrl()),
        ];

        // Extract collection IDs for batch loading
        if (is_array($payload)) {
            $context['collection_ids'] = $this->extractCollectionIds($payload);
        }

        return $context;
    }

    /**
     * Extract IDs from payload for batch loading in expanders
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function extractCollectionIds(array $payload): array
    {
        $ids = [];

        // Single item with ID
        if (isset($payload['id'])) {
            $ids['item_ids'] = [$payload['id']];
            $ids['single_item'] = true;
        } elseif (array_is_list($payload)) {
            $ids['item_ids'] = array_filter(array_column($payload, 'id'), static fn ($id): bool => (bool) $id);
            $ids['is_collection'] = true;
            $ids['collection_size'] = count($payload);
        } elseif (isset($payload['data']) && is_array($payload['data'])) {
            $ids['item_ids'] = array_filter(
                array_column($payload['data'], 'id'),
                static fn ($id): bool => (bool) $id
            );
            $ids['is_paginated'] = true;
            $ids['page'] = $payload['current_page'] ?? $payload['page'] ?? null;
            $ids['per_page'] = $payload['per_page'] ?? null;
            $ids['total'] = $payload['total'] ?? null;
        }

        return $ids;
    }

    /** @return array<string,mixed> */
    private function previewTree(FieldTree $tree): array
    {
        $walk = function (FieldNode $n) use (&$walk) {
            $out = [];
            foreach ($n->children() as $c) {
                $out[$c->name] = $walk($c);
            }
            return $out;
        };
        $root = [];
        foreach ($tree->roots() as $k => $n) {
            $root[$k] = $walk($n);
        }
        return $root;
    }
}
