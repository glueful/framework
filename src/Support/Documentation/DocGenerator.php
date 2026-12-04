<?php

declare(strict_types=1);

namespace Glueful\Support\Documentation;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Logging\FrameworkLogger;
use Psr\Log\LoggerInterface;

/**
 * API Documentation Generator
 *
 * Generates OpenAPI/Swagger documentation from JSON definition files.
 * Handles both table definitions and custom API endpoint documentation.
 * Supports both OpenAPI 3.0.x and 3.1.0 specifications.
 */
class DocGenerator
{
    /** @var array<string, mixed> OpenAPI paths storage */
    private array $paths = [];

    /** @var array<string, mixed> OpenAPI schemas storage */
    private array $schemas = [];

    /** @var list<mixed> Extension tags storage */
    private array $extensionTags = [];

    /** @var string|null Server URL discovered from merged definition files */
    private ?string $discoveredServerUrl = null;

    /** @var ResourceRouteExpander|null Resource route expander for {resource} expansion */
    private ?ResourceRouteExpander $resourceExpander = null;

    /** @var string OpenAPI version to use */
    private string $openApiVersion;
    private ?ApplicationContext $context;

    /** @var SecuritySchemeRegistry|null Security scheme registry; null until DI wiring is complete */
    private ?SecuritySchemeRegistry $registry = null;

    /** @var OperationIdGenerator Stable operation-id naming for SDK consumers. */
    private OperationIdGenerator $operationIds;

    /**
     * Constructor
     *
     * @param string|null $openApiVersion OpenAPI version to use (defaults to config value)
     */
    public function __construct(?string $openApiVersion = null, ?ApplicationContext $context = null)
    {
        $this->context = $context;
        $this->openApiVersion = $openApiVersion
            ?? $this->getConfig('documentation.openapi_version', '3.1.0');
        $this->operationIds = new OperationIdGenerator();
    }

    private function logger(): LoggerInterface
    {
        return FrameworkLogger::for($this->context);
    }

    /**
     * Set the security scheme registry for this generator.
     *
     * When set, replaces the hardcoded BearerAuth fallback with registry-driven
     * scheme resolution. Call before invoking any generation method.
     */
    public function setSecurityRegistry(SecuritySchemeRegistry $registry): void
    {
        $this->registry = $registry;
    }

    /**
     * Advertise ?fields= and ?expand= query parameters on a documented route.
     *
     * Call this from controller-reflection code when a route carries
     * #[Fields(allowed: [...], strict: true)]. The fields enum constrains
     * what generated SDKs surface in their typed query interfaces.
     *
     * @param list<string> $allowedFields Field paths permitted by the route
     */
    public function addRouteWithFieldsAttribute(
        string $method,
        string $path,
        array $allowedFields,
        bool $strict = true,
    ): void {
        $verb = strtolower($method);
        $existing = $this->paths[$path][$verb] ?? [];
        $parameters = $existing['parameters'] ?? [];

        $parameters[] = [
            'name' => 'fields',
            'in' => 'query',
            'description' => 'Comma-separated list of fields to include in the response'
                . ($strict ? ' (strict whitelist).' : '.'),
            'schema' => [
                'type' => 'array',
                'items' => ['type' => 'string', 'enum' => $allowedFields],
            ],
            'style' => 'form',
            'explode' => false,
        ];

        $parameters[] = [
            'name' => 'expand',
            'in' => 'query',
            'description' => 'Comma-separated list of related resources to expand.',
            'schema' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'style' => 'form',
            'explode' => false,
        ];

        $existing['parameters'] = $parameters;
        $this->paths[$path][$verb] = $existing;
    }

    /**
     * Merge a map of OpenAPI paths into the spec.
     *
     * Built for external path sources (e.g. {@see RouteReflectionDocGenerator})
     * to contribute operations alongside existing ones. The merge is per-method,
     * so an external source can add a verb to a path that already carries others
     * without clobbering them. Within a single path+verb, the supplied operation
     * wins (last write).
     *
     * @param array<string, mixed> $paths map of path => (verb => operation)
     */
    public function mergePaths(array $paths): void
    {
        foreach ($paths as $path => $methods) {
            foreach ((array) $methods as $verb => $operation) {
                $this->paths[$path][$verb] = $operation;
            }
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function securitySchemes(): array
    {
        return $this->registry?->getSchemes() ?? [
            'BearerAuth' => [
                'type' => 'http',
                'scheme' => 'bearer',
                'bearerFormat' => 'JWT',
                'description' => 'JWT Authorization header using the Bearer scheme',
            ],
        ];
    }

    /**
     * @param  list<string> $middleware
     * @return list<array<string, list<string>>>
     */
    private function securityFor(array $middleware): array
    {
        if ($this->registry !== null) {
            return $this->registry->securityFor($middleware);
        }
        return in_array('auth', $middleware, true) ? [['BearerAuth' => []]] : [];
    }

    /**
     * Build a unique, camelCase operationId for the given HTTP method + path.
     */
    private function operationId(string $method, string $path): string
    {
        return $this->operationIds->register(
            $this->operationIds->fromMethodAndPath($method, $path)
        );
    }

    /**
     * Build a standard error response block referencing the ErrorResponse schema.
     *
     * @return array{description: string, content: array<string, array<string, mixed>>}
     */
    private function errorResponse(string $description): array
    {
        return [
            'description' => $description,
            'content' => [
                'application/json' => [
                    'schema' => ['$ref' => '#/components/schemas/ErrorResponse'],
                ],
            ],
        ];
    }

    /**
     * Check if using OpenAPI 3.1.x
     *
     * @return bool True if using 3.1.x
     */
    private function isOpenApi31(): bool
    {
        return version_compare($this->openApiVersion, '3.1.0', '>=');
    }

    /**
     * Create a nullable type definition based on OpenAPI version
     *
     * In OpenAPI 3.0.x: { "type": "string", "nullable": true }
     * In OpenAPI 3.1.0: { "type": ["string", "null"] }
     *
     * @param string $type The base type
     * @param bool $nullable Whether the type is nullable
     * @return array<string, mixed> Type definition
     */
    private function createTypeDefinition(string $type, bool $nullable = false): array
    {
        if ($nullable && $this->isOpenApi31()) {
            return ['type' => [$type, 'null']];
        }

        $definition = ['type' => $type];
        if ($nullable) {
            $definition['nullable'] = true;
        }

        return $definition;
    }

    /**
     * Create a nullable type definition with format based on OpenAPI version
     *
     * @param string $type The base type
     * @param string $format The format
     * @param bool $nullable Whether the type is nullable
     * @return array<string, mixed> Type definition
     */
    private function createTypeWithFormat(string $type, string $format, bool $nullable = false): array
    {
        $definition = $this->createTypeDefinition($type, $nullable);
        $definition['format'] = $format;
        return $definition;
    }

    /**
     * Generate documentation from table definition
     *
     * Creates API documentation for database table endpoints.
     *
     * @param string $filename JSON definition file path
     */
    public function generateFromJson(string $filename): void
    {
        $jsonContent = file_get_contents($filename);
        if ($jsonContent === false || $jsonContent === '') {
            $this->logger()->warning('DocGenerator: Could not read table definition file', ['file' => $filename]);
            return;
        }

        $definition = json_decode($jsonContent, true);
        if ($definition === null || $definition === false) {
            $this->logger()->warning('DocGenerator: Invalid JSON in table definition file', ['file' => $filename]);
            return;
        }

        $tableName = $definition['table']['name'];
        // Use table name directly instead of JSON filename
        $resourcePath = strtolower($tableName);

        $this->addPathsFromJson($resourcePath, $tableName, $definition);
        $this->addSchemaFromJson($tableName, $definition);
    }

    /**
     * Generate documentation from custom API definition
     *
     * Creates API documentation for custom endpoints.
     *
     * @param string $filename Custom API definition file path
     */
    public function generateFromDocJson(string $filename): void
    {
        $jsonContent = file_get_contents($filename);
        if ($jsonContent === false || $jsonContent === '') {
            $this->logger()->warning(
                'DocGenerator: Could not read custom API definition file',
                ['file' => $filename]
            );
            return;
        }

        $definition = json_decode($jsonContent, true);
        if ($definition === null || $definition === false) {
            $this->logger()->warning(
                'DocGenerator: Invalid JSON in custom API definition file',
                ['file' => $filename]
            );
            return;
        }

        if (!isset($definition['doc'])) {
            $this->logger()->warning(
                "DocGenerator: Missing 'doc' key in custom API definition file",
                ['file' => $filename]
            );
            return;
        }

        // Process the documentation definition
        $this->addPathsFromDocJson($definition);
        $this->addSchemaFromDocJson($definition);
    }

    /**
     * Generate documentation from extension definitions
     *
     * Finds and processes OpenAPI definition files in extensions directories.
     *
     * @param string $extensionsPath Path to the extensions directory
     */
    public function generateFromExtensions(?string $extensionsPath = null): void
    {
        if ($extensionsPath === null) {
            $extensionsPath = $this->getConfig('documentation.paths.extension_definitions', '');
        }

        if (!is_dir($extensionsPath)) {
            $this->logger()->warning('Extensions documentation directory not found', ['path' => $extensionsPath]);
            return;
        }

        // Scan extension directories
        $extensionEntries = glob($extensionsPath . '/*');
        $extensionDirs = array_filter($extensionEntries === false ? [] : $extensionEntries, 'is_dir');

        foreach ($extensionDirs as $extDir) {
            $extName = basename($extDir);
            $extFiles = glob($extDir . '/*.json');
            if ($extFiles === false) {
                continue;
            }

            foreach ($extFiles as $extFile) {
                $this->mergeExtensionDefinition($extFile, $extName);
            }
        }
    }

    /**
     * Merge an explicit list of extension definition fragment files.
     *
     * Unlike {@see generateFromExtensions()}, which globs a whole directory and
     * therefore re-merges fragments left over from previous runs, this method
     * merges ONLY the files it is given. Callers pass the list of fragment files
     * produced by the current generation run, eliminating stale-fragment leakage.
     *
     * The extension name (used as the schema prefix) is derived from the parent
     * directory of each fragment, matching the {extDir}/{name}/{name}.json layout
     * used for hand-authored extension OpenAPI fragments.
     *
     * @param list<string> $files Absolute paths to extension fragment JSON files
     */
    public function generateFromExtensionFiles(array $files): void
    {
        foreach ($files as $file) {
            if (!is_string($file) || !is_file($file)) {
                continue;
            }
            $extName = basename(dirname($file));
            $this->mergeExtensionDefinition($file, $extName);
        }
    }

    /**
     * Merge extension OpenAPI definition into main documentation
     *
     * @param string $filePath Path to extension definition file
     * @param string $extName Extension name
     */
    private function mergeExtensionDefinition(string $filePath, string $extName): void
    {
        $this->mergeDefinition($filePath, $extName, 'extension');
    }

    /**
     * Generate documentation from main routes
     *
     * Finds and processes OpenAPI definition files for main routes.
     *
     * @param string $routesPath Path to the routes documentation directory
     */
    public function generateFromRoutes(?string $routesPath = null): void
    {
        if ($routesPath === null) {
            $routesPath = $this->getConfig('documentation.paths.route_definitions', '');
        }

        if (!is_dir($routesPath)) {
            $this->logger()->warning('Routes documentation directory not found', ['path' => $routesPath]);
            return;
        }

        // Process all route documentation files
        $routeFiles = glob($routesPath . '/*.json');
        if ($routeFiles === false) {
            return;
        }

        foreach ($routeFiles as $routeFile) {
            $routeName = basename($routeFile, '.json');
            $this->mergeRouteDefinition($routeFile, $routeName);
        }
    }

    /**
     * Merge an explicit list of route definition fragment files.
     *
     * Unlike {@see generateFromRoutes()}, which globs a whole directory and
     * therefore re-merges fragments left over from previous runs, this method
     * merges ONLY the files it is given — the fragments produced by the current
     * generation run — eliminating stale-fragment leakage.
     *
     * @param list<string> $files Absolute paths to route fragment JSON files
     */
    public function generateFromRouteFiles(array $files): void
    {
        foreach ($files as $file) {
            if (!is_string($file) || !is_file($file)) {
                continue;
            }
            $routeName = basename($file, '.json');
            $this->mergeRouteDefinition($file, $routeName);
        }
    }

    /**
     * Merge route OpenAPI definition into main documentation
     *
     * @param string $filePath Path to route definition file
     * @param string $routeName Route file name
     */
    private function mergeRouteDefinition(string $filePath, string $routeName): void
    {
        $this->mergeDefinition($filePath, "Route$routeName", 'route');
    }

    /**
     * Generate expanded resource routes documentation
     *
     * Takes routes with {resource} placeholder and expands them to
     * table-specific endpoints with full schema documentation.
     *
     * @param ResourceRouteExpander $expander Resource route expander instance
     */
    public function generateResourceRoutes(ResourceRouteExpander $expander): void
    {
        $this->resourceExpander = $expander;
        $tables = $expander->getTableSchemas();

        foreach ($tables as $tableName => $schema) {
            $this->addResourceEndpoints($tableName, $schema);
            $this->addResourceSchema($tableName, $schema);
        }
    }

    /**
     * Add resource CRUD endpoints for a table
     *
     * @param string $tableName Table name
     * @param array<string, mixed> $schema Table schema
     */
    private function addResourceEndpoints(string $tableName, array $schema): void
    {
        // Apply version prefix from config (resource routes are versioned)
        $version = $this->getConfig('app.versioning.current', '1');
        $basePath = "/v{$version}/{$tableName}";
        $isReadOnly = ($schema['x-access-mode'] ?? 'read-write') === 'read-only';
        $tag = "Table - {$tableName}";

        // GET /{table} - List resources
        $this->paths[$basePath]['get'] = [
            'tags' => [$tag],
            'summary' => "List {$tableName}",
            'description' => "Retrieves a paginated list of {$tableName} records",
            'operationId' => $this->operationId('GET', $basePath),
            'security' => $this->securityFor(['auth']),
            'parameters' => [
                [
                    'name' => 'page',
                    'in' => 'query',
                    'description' => 'Page number for pagination',
                    'schema' => ['type' => 'integer', 'default' => 1]
                ],
                [
                    'name' => 'limit',
                    'in' => 'query',
                    'description' => 'Number of items per page (max 100)',
                    'schema' => ['type' => 'integer', 'default' => 20, 'maximum' => 100]
                ],
                [
                    'name' => 'sort',
                    'in' => 'query',
                    'description' => 'Field to sort by',
                    'schema' => ['type' => 'string']
                ],
                [
                    'name' => 'order',
                    'in' => 'query',
                    'description' => 'Sort order',
                    'schema' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'default' => 'asc']
                ],
                [
                    'name' => 'fields',
                    'in' => 'query',
                    'description' => 'Comma-separated list of fields to return',
                    'schema' => ['type' => 'string']
                ],
                [
                    'name' => 'expand',
                    'in' => 'query',
                    'description' => 'Related resources to expand',
                    'schema' => ['type' => 'string']
                ]
            ],
            'responses' => [
                '200' => [
                    'description' => "{$tableName} retrieved successfully",
                    'content' => [
                        'application/json' => [
                            'schema' => (new PaginationSchemaBuilder())
                                ->envelopeFor("#/components/schemas/{$tableName}"),
                        ],
                    ],
                ],
                '403' => $this->errorResponse('Insufficient permissions'),
                '404' => $this->errorResponse('Resource not found')
            ]
        ];

        // GET /{table}/{uuid} - Get single resource
        $this->paths[$basePath . '/{uuid}']['get'] = [
            'tags' => [$tag],
            'summary' => "Get {$tableName} by UUID",
            'description' => "Retrieves a single {$tableName} record by its UUID",
            'operationId' => $this->operationId('GET', $basePath . '/{uuid}'),
            'security' => $this->securityFor(['auth']),
            'parameters' => [
                [
                    'name' => 'uuid',
                    'in' => 'path',
                    'required' => true,
                    'description' => 'Resource UUID',
                    'schema' => ['type' => 'string', 'format' => 'uuid']
                ],
                [
                    'name' => 'fields',
                    'in' => 'query',
                    'description' => 'Comma-separated list of fields to return',
                    'schema' => ['type' => 'string']
                ],
                [
                    'name' => 'expand',
                    'in' => 'query',
                    'description' => 'Related resources to expand',
                    'schema' => ['type' => 'string']
                ]
            ],
            'responses' => [
                '200' => [
                    'description' => "{$tableName} retrieved successfully",
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'success' => ['type' => 'boolean', 'example' => true],
                                    'message' => ['type' => 'string'],
                                    'data' => ['$ref' => "#/components/schemas/{$tableName}"]
                                ]
                            ]
                        ]
                    ]
                ],
                '403' => $this->errorResponse('Insufficient permissions'),
                '404' => $this->errorResponse('Resource not found')
            ]
        ];

        // Skip write operations for read-only tables (views)
        if ($isReadOnly) {
            return;
        }

        // POST /{table} - Create resource
        $this->paths[$basePath]['post'] = [
            'tags' => [$tag],
            'summary' => "Create {$tableName}",
            'description' => "Creates a new {$tableName} record",
            'operationId' => $this->operationId('POST', $basePath),
            'security' => $this->securityFor(['auth']),
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => "#/components/schemas/{$tableName}Input"]
                    ]
                ]
            ],
            'responses' => [
                '201' => [
                    'description' => "{$tableName} created successfully",
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'success' => ['type' => 'boolean', 'example' => true],
                                    'message' => ['type' => 'string'],
                                    'data' => ['$ref' => "#/components/schemas/{$tableName}"]
                                ]
                            ]
                        ]
                    ]
                ],
                '400' => $this->errorResponse('Invalid input data'),
                '403' => $this->errorResponse('Insufficient permissions')
            ]
        ];

        // PUT /{table}/{uuid} - Update resource
        $this->paths[$basePath . '/{uuid}']['put'] = [
            'tags' => [$tag],
            'summary' => "Update {$tableName}",
            'description' => "Updates an existing {$tableName} record",
            'operationId' => $this->operationId('PUT', $basePath . '/{uuid}'),
            'security' => $this->securityFor(['auth']),
            'parameters' => [
                [
                    'name' => 'uuid',
                    'in' => 'path',
                    'required' => true,
                    'description' => 'Resource UUID to update',
                    'schema' => ['type' => 'string', 'format' => 'uuid']
                ]
            ],
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => "#/components/schemas/{$tableName}Input"]
                    ]
                ]
            ],
            'responses' => [
                '200' => [
                    'description' => "{$tableName} updated successfully",
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'success' => ['type' => 'boolean', 'example' => true],
                                    'message' => ['type' => 'string'],
                                    'data' => ['$ref' => "#/components/schemas/{$tableName}"]
                                ]
                            ]
                        ]
                    ]
                ],
                '400' => $this->errorResponse('Invalid input data'),
                '403' => $this->errorResponse('Insufficient permissions'),
                '404' => $this->errorResponse('Resource not found')
            ]
        ];

        // DELETE /{table}/{uuid} - Delete resource
        $this->paths[$basePath . '/{uuid}']['delete'] = [
            'tags' => [$tag],
            'summary' => "Delete {$tableName}",
            'description' => "Deletes a {$tableName} record",
            'operationId' => $this->operationId('DELETE', $basePath . '/{uuid}'),
            'security' => $this->securityFor(['auth']),
            'parameters' => [
                [
                    'name' => 'uuid',
                    'in' => 'path',
                    'required' => true,
                    'description' => 'Resource UUID to delete',
                    'schema' => ['type' => 'string', 'format' => 'uuid']
                ]
            ],
            'responses' => [
                '200' => [
                    'description' => "{$tableName} deleted successfully",
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'success' => ['type' => 'boolean', 'example' => true],
                                    'message' => ['type' => 'string']
                                ]
                            ]
                        ]
                    ]
                ],
                '403' => $this->errorResponse('Insufficient permissions'),
                '404' => $this->errorResponse('Resource not found')
            ]
        ];
    }

    /**
     * Add resource schema from table definition
     *
     * Creates both read (full) and input (writable) schemas.
     *
     * @param string $tableName Table name
     * @param array<string, mixed> $schema Table schema from expander
     */
    private function addResourceSchema(string $tableName, array $schema): void
    {
        // Full schema for read operations
        $this->schemas[$tableName] = [
            'type' => 'object',
            'description' => "Schema for {$tableName}",
            'properties' => $schema['properties'] ?? [],
        ];

        if (isset($schema['required']) && count($schema['required']) > 0) {
            $this->schemas[$tableName]['required'] = $schema['required'];
        }

        // Input schema for create/update (excludes auto-generated fields)
        $inputProperties = [];
        $inputRequired = [];
        $autoFields = ['id', 'uuid', 'created_at', 'updated_at', 'deleted_at'];

        foreach ($schema['properties'] ?? [] as $fieldName => $fieldSchema) {
            if (!in_array($fieldName, $autoFields, true)) {
                $inputProperties[$fieldName] = $fieldSchema;

                // Add to required if it was required in original schema
                if (in_array($fieldName, $schema['required'] ?? [], true)) {
                    $inputRequired[] = $fieldName;
                }
            }
        }

        $this->schemas[$tableName . 'Input'] = [
            'type' => 'object',
            'description' => "Input schema for creating/updating {$tableName}",
            'properties' => $inputProperties,
        ];

        if (count($inputRequired) > 0) {
            $this->schemas[$tableName . 'Input']['required'] = $inputRequired;
        }
    }

    /**
     * Merge OpenAPI definition into main documentation
     *
     * Shared method for merging extension and route definitions.
     *
     * @param string $filePath Path to definition file
     * @param string $schemaPrefix Prefix for schema names
     * @param string $type Definition type for error messages ('extension' or 'route')
     */
    private function mergeDefinition(string $filePath, string $schemaPrefix, string $type): void
    {
        $jsonContent = file_get_contents($filePath);
        if ($jsonContent === false || $jsonContent === '') {
            $this->logger()->warning(
                'DocGenerator: Could not read definition file',
                ['type' => $type, 'file' => $filePath]
            );
            return;
        }

        $definition = json_decode($jsonContent, true);
        if ($definition === null || $definition === false) {
            $this->logger()->warning(
                'DocGenerator: Invalid JSON in definition file',
                ['type' => $type, 'file' => $filePath]
            );
            return;
        }

        // Merge paths
        if (isset($definition['paths']) && is_array($definition['paths'])) {
            foreach ($definition['paths'] as $path => $methods) {
                $this->paths[$path] = $methods;
            }
        }

        // Merge schemas
        if (isset($definition['components']['schemas']) && is_array($definition['components']['schemas'])) {
            foreach ($definition['components']['schemas'] as $name => $schema) {
                $this->schemas[$schemaPrefix . $name] = $schema;
            }
        }

        // Merge tags
        if (isset($definition['tags']) && is_array($definition['tags'])) {
            foreach ($definition['tags'] as $tag) {
                $this->extensionTags[] = $tag;
            }
        }

        // Capture server URL from definition files as fallback
        if (
            $this->discoveredServerUrl === null
            && isset($definition['servers'][0]['url'])
            && is_string($definition['servers'][0]['url'])
            && $definition['servers'][0]['url'] !== ''
        ) {
            $this->discoveredServerUrl = $definition['servers'][0]['url'];
        }
    }

    /**
     * Get complete OpenAPI specification
     *
     * Returns the full OpenAPI/Swagger documentation as JSON string.
     *
     * @return string OpenAPI specification JSON
     */
    public function getSwaggerJson(): string
    {
        // Apply the configured tag allow/deny filter before anything downstream reads the paths
        // (schema prune, transformPaths, and the tag list all derive from $this->paths), so
        // dropped operations take their now-unreferenced tags + schemas with them.
        $this->paths = self::filterPathsByTags(
            $this->paths,
            $this->configList('documentation.options.tags.include'),
            $this->configList('documentation.options.tags.exclude'),
        );

        // Canonicalize ordering so the serialized spec is deterministic regardless of the
        // insertion order mergePaths()/generateFrom*() built it in: path keys lexicographic,
        // and within each path item, HTTP method operations in a fixed order followed by
        // non-operation keys (parameters, $ref, summary, servers, …) lexicographically.
        $this->paths = self::canonicalizePaths($this->paths);

        $baseUrl = '';
        if ($this->context !== null && function_exists('api_url')) {
            $baseUrl = api_url($this->context);
        }
        if ($baseUrl === '') {
            $baseUrl = rtrim((string) $this->getConfig('app.urls.base', ''), '/');
        }
        if ($baseUrl === '' && $this->discoveredServerUrl !== null) {
            $baseUrl = $this->discoveredServerUrl;
        }
        if ($baseUrl === '') {
            $baseUrl = '/';
        }

        // Build webhooks first so the optional schema prune can see the $refs they carry.
        $webhooks = [];
        $webhooksConfig = $this->getConfig('documentation.webhooks', []);
        if (is_array($webhooksConfig) && $webhooksConfig !== [] && $this->isOpenApi31()) {
            // Document the header deliveries are actually signed with (api.webhooks.signature_header).
            $header = \Glueful\Api\Webhooks\WebhookSignature::getHeaderName($this->context);
            $webhooks = (new WebhookDocsBuilder($header))->build($webhooksConfig);
        }

        // Default component schemas are unioned for convenience. When opted in, drop the
        // ones nothing references so SDK/codegen tools don't emit dead types. Schemas that
        // came from route/extension fragments ($this->schemas) are always kept.
        $schemas = array_merge($this->getDefaultSchemas(), $this->schemas);
        if ((bool) $this->getConfig('documentation.options.prune_unreferenced_schemas', false)) {
            $schemas = self::pruneUnreferencedSchemas($schemas, $this->schemas, $this->paths, $webhooks);
        }

        $swagger = [
            'openapi' => $this->openApiVersion,
            'info' => $this->buildInfoSection(),
            'servers' => $this->getConfig('documentation.servers', [
                [
                    'url' => $baseUrl,
                    'description' => 'API Server'
                ]
            ]),
            'components' => [
                'securitySchemes' => $this->securitySchemes(),
                'schemas' => $this->transformSchemas($schemas)
            ],
            'paths' => $this->transformPaths($this->paths),
            'tags' => $this->generateTags()
        ];

        // Add JSON Schema dialect for OpenAPI 3.1
        if ($this->isOpenApi31()) {
            $swagger['jsonSchemaDialect'] = 'https://json-schema.org/draft/2020-12/schema';
        }

        if ($webhooks !== []) {
            $swagger['webhooks'] = $webhooks;
        }

        return json_encode($swagger, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    /**
     * Read a config value as a clean list of non-empty, trimmed strings.
     *
     * @return list<string>
     */
    private function configList(string $key): array
    {
        $raw = $this->getConfig($key, []);
        if (!is_array($raw)) {
            return [];
        }
        return array_values(array_filter(
            array_map(static fn($v): string => is_scalar($v) ? trim((string) $v) : '', $raw),
            static fn(string $v): bool => $v !== ''
        ));
    }

    /**
     * Filter operations by their tags using allow/deny lists, dropping any path item left with no
     * operations. Pure + static so it can be unit-tested directly, independent of config/context.
     *
     * Keep rule per operation: (include empty OR its tags intersect include) AND (its tags do not
     * intersect exclude). Deny WINS. An untagged operation passes an empty include-list but fails a
     * non-empty one. Path-item-level keys (`parameters`, `$ref`, `summary`, `servers`, …) are
     * preserved as-is; a path left with only such keys (no operations) is dropped.
     *
     * @param array<string, mixed> $paths    path => (verb|key) => operation
     * @param list<string>         $include   allow-list (empty = all tags allowed)
     * @param list<string>         $exclude   deny-list (takes precedence)
     * @return array<string, mixed>
     */
    public static function filterPathsByTags(array $paths, array $include, array $exclude): array
    {
        if ($include === [] && $exclude === []) {
            return $paths;
        }

        $methods = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];
        $includeSet = array_flip($include);
        $excludeSet = array_flip($exclude);

        $out = [];
        foreach ($paths as $path => $item) {
            if (!is_array($item)) {
                $out[$path] = $item;
                continue;
            }
            $kept = [];
            foreach ($item as $key => $operation) {
                // Preserve non-operation keys on the path item (parameters, $ref, summary, …).
                if (!in_array(strtolower((string) $key), $methods, true)) {
                    $kept[$key] = $operation;
                    continue;
                }
                $tags = (is_array($operation) && isset($operation['tags']) && is_array($operation['tags']))
                    ? array_values(array_map('strval', $operation['tags']))
                    : [];
                if (self::tagsPass($tags, $includeSet, $excludeSet)) {
                    $kept[$key] = $operation;
                }
            }
            // Keep the path only if at least one operation survived.
            foreach (array_keys($kept) as $key) {
                if (in_array(strtolower((string) $key), $methods, true)) {
                    $out[$path] = $kept;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Canonical HTTP method order applied within each path item, per OpenAPI's own
     * Path Item Object field listing.
     */
    private const METHOD_ORDER = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /**
     * Reorder the paths object into a deterministic, insertion-order-independent shape:
     * path keys sorted lexicographically, and within each path item, HTTP method
     * operations ordered `get, put, post, delete, options, head, patch, trace`, followed
     * by any non-operation keys (`parameters`, `$ref`, `summary`, `servers`, …) sorted
     * lexicographically. Non-array path entries (e.g. a bare `$ref` string) pass through
     * untouched. Pure + static so it can be unit-tested directly.
     *
     * @param array<string, mixed> $paths path => (verb|key) => operation
     * @return array<string, mixed>
     */
    private static function canonicalizePaths(array $paths): array
    {
        uksort($paths, 'strcmp');

        $methodRank = array_flip(self::METHOD_ORDER);

        foreach ($paths as $path => $item) {
            if (!is_array($item)) {
                continue;
            }

            $operationKeys = [];
            $otherKeys = [];
            foreach (array_keys($item) as $key) {
                if (isset($methodRank[strtolower((string) $key)])) {
                    $operationKeys[] = $key;
                } else {
                    $otherKeys[] = $key;
                }
            }

            usort(
                $operationKeys,
                static fn($a, $b): int => $methodRank[strtolower((string) $a)] <=> $methodRank[strtolower((string) $b)]
            );
            usort($otherKeys, static fn($a, $b): int => strcmp((string) $a, (string) $b));

            $ordered = [];
            foreach ([...$operationKeys, ...$otherKeys] as $key) {
                $ordered[$key] = $item[$key];
            }
            $paths[$path] = $ordered;
        }

        return $paths;
    }

    /**
     * @param list<string>          $tags
     * @param array<string, int>    $includeSet
     * @param array<string, int>    $excludeSet
     */
    private static function tagsPass(array $tags, array $includeSet, array $excludeSet): bool
    {
        foreach ($tags as $t) {
            if (isset($excludeSet[$t])) {
                return false; // deny wins
            }
        }
        if ($includeSet === []) {
            return true; // no allow-list => allow
        }
        foreach ($tags as $t) {
            if (isset($includeSet[$t])) {
                return true;
            }
        }
        return false; // allow-list set but nothing matched
    }

    /**
     * Drop component schemas that nothing references.
     *
     * Computes the set of schemas reachable (transitively) from the operations
     * (`$paths`), the `$webhooks`, and the always-kept schemas, then returns only those
     * — except every schema in `$alwaysKeep` is retained regardless (those came from
     * route/extension fragments and were documented on purpose). This targets the
     * unconditional default-schema grab-bag without touching explicitly-documented types.
     *
     * Pure + static so it can be unit-tested directly, independent of config/context.
     *
     * @param array<string, mixed> $allSchemas  default schemas merged with $alwaysKeep
     * @param array<string, mixed> $alwaysKeep  schemas from fragments — never pruned
     * @param array<string, mixed> $paths       OpenAPI paths object
     * @param array<string, mixed> $webhooks    OpenAPI webhooks object (may be empty)
     * @return array<string, mixed> the pruned schema map (original key order preserved)
     */
    public static function pruneUnreferencedSchemas(
        array $allSchemas,
        array $alwaysKeep,
        array $paths,
        array $webhooks
    ): array {
        // Seed reachability from the paths, the webhooks, and every always-kept schema —
        // anything they reference (directly) must survive.
        $reachable = self::collectSchemaRefs($paths);
        foreach (self::collectSchemaRefs($webhooks) as $name => $_) {
            $reachable[$name] = true;
        }
        foreach ($alwaysKeep as $schema) {
            foreach (self::collectSchemaRefs($schema) as $name => $_) {
                $reachable[$name] = true;
            }
        }

        // Expand transitively through referenced schemas until the set stops growing.
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach (array_keys($reachable) as $name) {
                if (!isset($allSchemas[$name])) {
                    continue;
                }
                foreach (self::collectSchemaRefs($allSchemas[$name]) as $dep => $_) {
                    if (!isset($reachable[$dep])) {
                        $reachable[$dep] = true;
                        $changed = true;
                    }
                }
            }
        }

        $kept = [];
        foreach ($allSchemas as $name => $def) {
            if (isset($alwaysKeep[$name]) || isset($reachable[$name])) {
                $kept[$name] = $def;
            }
        }
        return $kept;
    }

    /**
     * Collect every `#/components/schemas/<Name>` reference found anywhere in a node.
     *
     * @param mixed $node
     * @return array<string, true> set of referenced schema names
     */
    private static function collectSchemaRefs(mixed $node): array
    {
        $found = [];
        if (is_array($node)) {
            foreach ($node as $key => $value) {
                if (
                    $key === '$ref'
                    && is_string($value)
                    && preg_match('~^#/components/schemas/(.+)$~', $value, $m) === 1
                ) {
                    $found[$m[1]] = true;
                } elseif (is_array($value)) {
                    foreach (self::collectSchemaRefs($value) as $name => $_) {
                        $found[$name] = true;
                    }
                }
            }
        }
        return $found;
    }

    /**
     * Transform schemas based on OpenAPI version
     *
     * Converts nullable syntax between 3.0.x and 3.1.0 formats.
     *
     * @param array<string, mixed> $schemas Schemas to transform
     * @return array<string, mixed> Transformed schemas
     */
    private function transformSchemas(array $schemas): array
    {
        if (!$this->isOpenApi31()) {
            return $schemas;
        }

        return array_map([$this, 'transformSchema'], $schemas);
    }

    /**
     * Transform inline path-operation schemas for OpenAPI 3.1 compatibility.
     *
     * {@see transformSchemas()} only normalises `components.schemas`, so inline
     * schemas declared directly on operations (request bodies, responses,
     * parameters) kept their 3.0-style `nullable: true`. This walks every
     * operation's `parameters[].schema`, `requestBody.content.*.schema`, and
     * `responses.*.content.*.schema` and runs {@see transformSchema()} over them,
     * so a reflected DTO property emitting `nullable: true` renders as the 3.1
     * `type: [T, 'null']` array form. A no-op under 3.0.x.
     *
     * @param  array<string, mixed> $paths
     * @return array<string, mixed>
     */
    private function transformPaths(array $paths): array
    {
        if (!$this->isOpenApi31()) {
            return $paths;
        }

        foreach ($paths as $path => $methods) {
            if (!is_array($methods)) {
                continue;
            }
            foreach ($methods as $verb => $operation) {
                if (is_array($operation)) {
                    $paths[$path][$verb] = $this->transformOperationSchemas($operation);
                }
            }
        }

        return $paths;
    }

    /**
     * Transform the inline schemas carried by a single operation object.
     *
     * @param  array<string, mixed> $operation
     * @return array<string, mixed>
     */
    private function transformOperationSchemas(array $operation): array
    {
        if (isset($operation['parameters']) && is_array($operation['parameters'])) {
            foreach ($operation['parameters'] as $i => $parameter) {
                if (is_array($parameter) && isset($parameter['schema']) && is_array($parameter['schema'])) {
                    $operation['parameters'][$i]['schema'] = $this->transformSchema($parameter['schema']);
                }
            }
        }

        if (isset($operation['requestBody']['content']) && is_array($operation['requestBody']['content'])) {
            $operation['requestBody']['content'] =
                $this->transformContentSchemas($operation['requestBody']['content']);
        }

        if (isset($operation['responses']) && is_array($operation['responses'])) {
            foreach ($operation['responses'] as $status => $response) {
                if (is_array($response) && isset($response['content']) && is_array($response['content'])) {
                    $operation['responses'][$status]['content'] =
                        $this->transformContentSchemas($response['content']);
                }
            }
        }

        return $operation;
    }

    /**
     * Run {@see transformSchema()} over each media-type schema in a `content` map.
     *
     * @param  array<string, mixed> $content
     * @return array<string, mixed>
     */
    private function transformContentSchemas(array $content): array
    {
        foreach ($content as $mediaType => $media) {
            if (is_array($media) && isset($media['schema']) && is_array($media['schema'])) {
                $content[$mediaType]['schema'] = $this->transformSchema($media['schema']);
            }
        }

        return $content;
    }

    /**
     * Transform a single schema for OpenAPI 3.1 compatibility
     *
     * @param array<string, mixed> $schema Schema to transform
     * @return array<string, mixed> Transformed schema
     */
    private function transformSchema(array $schema): array
    {
        // Handle nullable property - convert to type array for 3.1
        if (isset($schema['nullable']) && $schema['nullable'] === true && isset($schema['type'])) {
            $type = $schema['type'];
            if (is_string($type)) {
                $schema['type'] = [$type, 'null'];
            }
            unset($schema['nullable']);
        }

        // Recursively transform nested properties
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            $schema['properties'] = array_map([$this, 'transformSchema'], $schema['properties']);
        }

        // Transform items for array types
        if (isset($schema['items']) && is_array($schema['items'])) {
            $schema['items'] = $this->transformSchema($schema['items']);
        }

        // Transform allOf, anyOf, oneOf
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            if (isset($schema[$keyword]) && is_array($schema[$keyword])) {
                $schema[$keyword] = array_map([$this, 'transformSchema'], $schema[$keyword]);
            }
        }

        // Transform additionalProperties if it's a schema
        if (isset($schema['additionalProperties']) && is_array($schema['additionalProperties'])) {
            $schema['additionalProperties'] = $this->transformSchema($schema['additionalProperties']);
        }

        return $schema;
    }

    /**
     * Build the info section of the OpenAPI specification
     *
     * @return array<string, mixed> Info section data
     */
    private function buildInfoSection(): array
    {
        $info = [
            'title' => $this->getConfig(
                'documentation.info.title',
                $this->getConfig('app.name', 'API Documentation')
            ),
            'version' => $this->getConfig(
                'documentation.info.version',
                $this->getConfig('app.version_full', '1.0.0')
            ),
            'description' => $this->getConfig(
                'documentation.info.description',
                'Auto-generated API documentation'
            ),
        ];

        // Add contact info if provided
        $contact = $this->getConfig('documentation.info.contact', []);
        $contactName = $contact['name'] ?? '';
        $contactEmail = $contact['email'] ?? '';
        $contactUrl = $contact['url'] ?? '';
        if ($contactName !== '' || $contactEmail !== '' || $contactUrl !== '') {
            $info['contact'] = array_filter($contact, fn($v) => $v !== '');
        }

        // Add license info if provided
        $license = $this->getConfig('documentation.info.license', []);
        $licenseName = $license['name'] ?? '';
        if ($licenseName !== '') {
            $licenseInfo = array_filter($license, fn($v) => $v !== '');

            // OpenAPI 3.1 supports SPDX identifier for licenses
            if ($this->isOpenApi31()) {
                $identifier = $license['identifier'] ?? '';
                if ($identifier !== '') {
                    $licenseInfo['identifier'] = $identifier;
                }
            }

            $info['license'] = $licenseInfo;
        }

        return $info;
    }

    private function getConfig(string $key, mixed $default = null): mixed
    {
        if ($this->context === null) {
            return $default;
        }

        return config($this->context, $key, $default);
    }

    /**
     * Add paths from table definition
     *
     * Generates endpoint documentation for standard CRUD operations.
     *
     * @param string $resource API resource name
     * @param string $tableName Database table name
     * @param array $definition Table definition data
     */
    /**
     * @param string $resource
     * @param string $tableName
     * @param array<string, mixed> $definition
     */
    private function addPathsFromJson(string $resource, string $tableName, array $definition): void
    {
        $access = $definition['access']['mode'] ?? 'r';
        $basePath = "/{$resource}";
        $this->paths[$basePath] = [];

        // For views (starting with vw_), only add GET method
        if (str_starts_with($tableName, 'vw_')) {
            $this->paths[$basePath]['get'] = [
                // 'tags' => [$resource],
                'tags' => ["Table - {$resource}"],
                'summary' => "List {$tableName}",
                'description' => "View-only endpoint for {$tableName}",
                'parameters' => [
                    ...$this->getCommonParameters(),
                    ...$this->getFilterParameters()
                ],
                'responses' => $this->getCommonResponses($tableName)
            ];
            return;
        }

        // Rest of the CRUD operations remain the same
        if (str_contains($access, 'r')) {
            $this->paths[$basePath]['get'] = [
                // 'tags' => [$resource],
                'tags' => ["Table - {$resource}"],
                'summary' => "List {$tableName}",
                'description' => "Retrieve a list of {$tableName} records",
                'security' => $this->securityFor(['auth']),
                'parameters' => [
                    ...$this->getCommonParameters(),
                    ...$this->getFilterParameters()
                ],
                'responses' => $this->getCommonResponses($tableName)
            ];
        }

        if (str_contains($access, 'w')) {
            // POST uses schema without ID
            $this->paths[$basePath]['post'] = [
                // 'tags' => [$resource],
                'tags' => ["Table - {$resource}"],
                'summary' => "Create new {$tableName}",
                'description' => "Create a new {$tableName} record",
                'security' => $this->securityFor(['auth']),
                'requestBody' => [
                    'required' => true,
                    'content' => [
                        'application/json' => [
                            'schema' => ['$ref' => "#/components/schemas/{$tableName}"]
                        ]
                    ]
                ],
                'responses' => [
                    '201' => [
                        'description' => 'Record created successfully',
                        'content' => [
                            'application/json' => [
                                'schema' => ['$ref' => "#/components/schemas/{$tableName}Update"]
                            ]
                        ]
                    ],
                    ...$this->getErrorResponses()
                ]
            ];

            // PUT uses schema with ID
            $this->paths[$basePath . '/{id}']['put'] = [
                // 'tags' => [$resource],
                'tags' => ["Table - {$resource}"],
                'summary' => "Update {$tableName}",
                'description' => "Update an existing {$tableName} record",
                'security' => $this->securityFor(['auth']),
                'parameters' => [
                    [
                        'name' => 'id',
                        'in' => 'path',
                        'required' => true,
                        'schema' => ['type' => 'integer']
                    ],
                    ...$this->getCommonParameters()
                ],
                'requestBody' => [
                    'required' => true,
                    'content' => [
                        'application/json' => [
                            'schema' => ['$ref' => "#/components/schemas/{$tableName}Update"]
                        ]
                    ]
                ],
                'responses' => [
                    '200' => [
                        'description' => 'Record updated successfully',
                        'content' => [
                            'application/json' => [
                                'schema' => ['$ref' => "#/components/schemas/{$tableName}"]
                            ]
                        ]
                    ],
                    ...$this->getErrorResponses()
                ]
            ];

            $this->paths[$basePath . '/{id}']['delete'] = [
                // 'tags' => [$resource],
                'tags' => ["Table - {$resource}"],
                'summary' => "Delete {$tableName}",
                'description' => "Delete a {$tableName} record",
                'security' => $this->securityFor(['auth']),
                'parameters' => [
                    [
                        'name' => 'id',
                        'in' => 'path',
                        'required' => true,
                        'schema' => ['type' => 'integer']
                    ],
                    ...$this->getCommonParameters()
                ],
                'responses' => [
                    '200' => [
                        'description' => 'Record deleted successfully'
                    ],
                    ...$this->getErrorResponses()
                ]
            ];
        }
    }

    /**
     * Add paths from custom API definition
     *
     * Generates endpoint documentation for custom API endpoints.
     *
     * @param array<string, mixed> $definition Custom API definition
     */
    private function addPathsFromDocJson(array $definition): void
    {
        $docName = $definition['doc']['name'];
        $method = strtolower($definition['doc']['method']);
        $isPublic = $definition['doc']['is_public'] ?? false;
        $consumes = $definition['doc']['consumes'] ?? ['application/json'];

        $basePath = "/{$docName}";
        $this->paths[$basePath] = [];

        // Build request schema
        $properties = [];
        $required = [];

        foreach ($definition['doc']['fields'] as $field) {
            $fieldName = $field['name'];
            $apiField = $field['api_field'] ?? $fieldName;

            $properties[$apiField] = [
                'type' => $this->inferTypeFromJson($field['type']),
                'description' => $field['description'] ?? $fieldName
            ];

            $nullable = $field['nullable'] ?? true;
            if ($nullable !== true) {
                $required[] = $apiField;
            }
        }

        // Create schema for this endpoint
        $schemaName = str_replace(['/'], '', ucwords($docName, '/'));
        $this->schemas[$schemaName] = [
            'type' => 'object',
            'properties' => $properties
        ];

        if (count($required) > 0) {
            $this->schemas[$schemaName]['required'] = $required;
        }

        // Build content object based on consumes array
        $content = [];
        foreach ($consumes as $mediaType) {
            if ($mediaType === 'multipart/form-data') {
                $content[$mediaType] = [
                    'schema' => [
                        'type' => 'object',
                        'properties' => $properties
                    ]
                ];
            } else {
                $content[$mediaType] = [
                    'schema' => ['$ref' => "#/components/schemas/{$schemaName}"]
                ];
            }
        }

        // Add custom response schema if provided
        if (isset($definition['doc']['response'])) {
            $responseSchemaName = $schemaName . 'Response';
            $this->schemas[$responseSchemaName] = $definition['doc']['response'];
            $responses = [
                '200' => [
                    'description' => 'Successful operation',
                    'content' => [
                        'application/json' => [
                            'schema' => ['$ref' => "#/components/schemas/{$responseSchemaName}"]
                        ]
                    ]
                ],
                ...$this->getErrorResponses()
            ];
        } else {
            $responses = $this->getCommonResponses($schemaName);
        }

        // Add path operation
        $this->paths[$basePath][$method] = [
            'tags' => [explode('/', $docName)[0]],
            'summary' => ucwords(str_replace('-', ' ', basename($docName))),
            'description' => "Endpoint for " . str_replace('-', ' ', $docName),
            'security' => $isPublic === true ? [] : $this->securityFor(['auth']),
            'requestBody' => [
                'required' => true,
                'content' => $content
            ],
            'responses' => $responses
        ];
    }

    /**
     * Process table fields
     *
     * Validates and processes field definitions from table configuration.
     *
     * @param array<string, mixed> $definition Table definition
     * @return array<string, mixed> Processed fields
     */
    private function processFields(array $definition): array
    {
        // Log the full definition for debugging
        // error_log("Processing definition: " . json_encode($definition, JSON_PRETTY_PRINT));

        if (!isset($definition['table']) || !isset($definition['fields'])) {
            $tableName = $definition['name'] ?? 'unknown';
            // error_log("Table structure missing for: $tableName");
            return [];
        }

        // Verify fields is an array
        if (!is_array($definition['fields'])) {
            $tableName = $definition['name'] ?? 'unknown';
            $this->logger()->warning('Fields is not an array for table', ['table' => $tableName]);
            return [];
        }

        return $definition['fields'];
    }

    /**
     * Add schema from table definition
     *
     * Creates OpenAPI schemas for table data structures.
     *
     * @param string $tableName Database table name
     * @param array<string, mixed> $definition Table definition data
     */
    private function addSchemaFromJson(string $tableName, array $definition): void
    {
        $properties = [];
        $required = [];

        $fields = $this->processFields($definition['table'] ?? []);
        if (count($fields) === 0) {
            // Handle missing or empty fields gracefully
            return;
        }

        foreach ($fields as $field) {
            $fieldName = $field['name'];
            $apiField = $field['api_field'] ?? $fieldName;

            // Skip ID and UUID fields for POST schema
            if (strtolower($fieldName) === 'id' || strtolower($fieldName) === 'uuid') {
                continue;
            }
            $fieldType = $field['type'] ?? '';
            $properties[$apiField] = [
                'type' => $this->inferTypeFromJson($fieldType),
                'description' => $field['description'] ?? $fieldName
            ];

            $nullable = $field['nullable'] ?? true;
            if ($nullable !== true) {
                $required[] = $apiField;
            }
        }

        $this->schemas[$tableName] = [
            'type' => 'object',
            'properties' => $properties
        ];

        if (count($required) > 0) {
            $this->schemas[$tableName]['required'] = $required;
        }

        // Create separate schema for PUT/PATCH that includes ID
        $this->schemas[$tableName . 'Update'] = [
            'type' => 'object',
            'properties' => array_merge(
                [
                    'id' => ['type' => 'string', 'format' => 'uuid'],
                    'uuid' => ['type' => 'string', 'format' => 'uuid']
                ],
                $properties
            )
        ];
    }

    /**
     * Add schema from custom API definition
     *
     * Creates OpenAPI schemas for custom API endpoints.
     *
     * @param array<string, mixed> $definition Custom API definition
     * @return string Generated schema name
     */
    private function addSchemaFromDocJson(array $definition): string
    {
        $docName = $definition['doc']['name'];
        $schemaName = str_replace(['/'], '', ucwords($docName, '/'));

        $properties = [];
        $required = [];

        foreach ($definition['doc']['fields'] as $field) {
            $fieldName = $field['name'];
            $apiField = $field['api_field'] ?? $fieldName;

            $properties[$apiField] = [
                'type' => $this->inferTypeFromJson($field['type']),
                'description' => $field['description'] ?? $fieldName
            ];

            // Special handling for file type
            if ($field['type'] === 'file') {
                $properties[$apiField]['format'] = 'binary';
            }
            // Special handling for base64
            if ($field['type'] === 'longtext' && str_contains($field['description'], 'base64')) {
                $properties[$apiField]['format'] = 'base64';
            }

            $nullable = $field['nullable'] ?? true;
            if ($nullable !== true) {
                $required[] = $apiField;
            }
        }

        // Create request schema
        $this->schemas[$schemaName] = [
            'type' => 'object',
            'properties' => $properties
        ];

        if (count($required) > 0) {
            $this->schemas[$schemaName]['required'] = $required;
        }

        // Create response schema
        if (isset($definition['doc']['response'])) {
            $this->schemas[$schemaName . 'Response'] = $definition['doc']['response'];
        }

        // Create multipart schema if needed
        $consumes = $definition['doc']['consumes'] ?? [];
        if (in_array('multipart/form-data', $consumes, true)) {
            $this->schemas[$schemaName . 'Multipart'] = [
                'type' => 'object',
                'properties' => array_map(function ($prop) {
                    // Convert file properties for multipart
                    if (isset($prop['format']) && $prop['format'] === 'binary') {
                        return [
                            'type' => 'string',
                            'format' => 'binary',
                            'description' => $prop['description']
                        ];
                    }
                    return $prop;
                }, $properties)
            ];
        }

        return $schemaName;
    }

    /**
     * Infer OpenAPI type from database type
     *
     * Maps database column types to OpenAPI data types.
     *
     * @param string $dbType Database column type
     * @return string OpenAPI data type
     */
    private function inferTypeFromJson(string $dbType): string
    {
        // Handle null or empty type
        if ($dbType === '') {
            return 'string'; // Default to string type
        }
        if (str_contains($dbType, 'int')) {
            return 'integer';
        }
        if (str_contains($dbType, 'decimal') || str_contains($dbType, 'float') || str_contains($dbType, 'double')) {
            return 'number';
        }
        if (str_contains($dbType, 'datetime') || str_contains($dbType, 'timestamp')) {
            return 'string';
        }
        if (str_contains($dbType, 'bool')) {
            return 'boolean';
        }
        return 'string';
    }

    /**
     * Get common API parameters
     *
     * Returns standard parameters used across endpoints.
     *
     * @return array<int, array<string, mixed>> Common parameters definition
     */
    private function getCommonParameters(): array
    {
        return [
            [
                'name' => 'fields',
                'in' => 'query',
                'description' => 'Comma-separated list of fields to return',
                'schema' => ['type' => 'string']
            ]
        ];
    }

    /**
     * Get filter parameters
     *
     * Returns standard filtering and pagination parameters.
     *
     * @return array<int, array<string, mixed>> Filter parameters definition
     */
    private function getFilterParameters(): array
    {
        return [
            [
                'name' => 'filter',
                'in' => 'query',
                'description' => 'Filter criteria',
                'schema' => ['type' => 'string']
            ],
            [
                'name' => 'orderby',
                'in' => 'query',
                'description' => 'Sort order (field:direction)',
                'schema' => ['type' => 'string']
            ],
            [
                'name' => 'limit',
                'in' => 'query',
                'schema' => ['type' => 'integer', 'default' => 20]
            ],
            [
                'name' => 'offset',
                'in' => 'query',
                'schema' => ['type' => 'integer', 'default' => 0]
            ]
        ];
    }

    /**
     * Get common response definitions
     *
     * Returns standard API response structures.
     *
     * @param string $tableName Related table name
     * @return array<int|string, mixed> Response definitions
     */
    private function getCommonResponses(string $tableName): array
    {
        return [
            '200' => [
                'description' => 'Successful operation',
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'success' => [
                                    'type' => 'boolean',
                                    'default' => true,
                                    'example' => true
                                ],
                                'message' => [
                                    'type' => 'string'
                                ],
                                'data' => [
                                    'type' => 'array',
                                    'items' => ['$ref' => "#/components/schemas/{$tableName}"]
                                ]
                                // 'meta' => [
                                //     '$ref' => '#/components/schemas/PaginationMeta'
                                // ]
                            ],
                            'required' => ['success', 'message', 'data']
                        ]
                    ]
                ]
            ],
            '401' => [
                'description' => 'Unauthorized',
                'content' => [
                    'application/json' => [
                        'schema' => [
                            '$ref' => '#/components/schemas/ErrorResponse'
                        ]
                    ]
                ]
            ]
        ];
    }

    /**
     * Get error response definitions
     *
     * Returns standard error response structures.
     *
     * @return array<int|string, mixed> Error response definitions
     */
    private function getErrorResponses(): array
    {
        return [
            '400' => [
                'description' => 'Bad request',
                'content' => [
                    'application/json' => [
                        'schema' => [
                            '$ref' => '#/components/schemas/ErrorResponse'
                        ]
                    ]
                ]
            ],
            '401' => [
                'description' => 'Unauthorized',
                'content' => [
                    'application/json' => [
                        'schema' => [
                            '$ref' => '#/components/schemas/ErrorResponse'
                        ]
                    ]
                ]
            ],
            '404' => [
                'description' => 'Record not found',
                'content' => [
                    'application/json' => [
                        'schema' => [
                            '$ref' => '#/components/schemas/ErrorResponse'
                        ]
                    ]
                ]
            ]
        ];
    }

    /**
     * Get default OpenAPI schemas
     *
     * Returns base schemas used across the API.
     *
     * @return array<string, mixed> Default schemas
     */
    private function getDefaultSchemas(): array
    {
        $paginationComponents = (new PaginationSchemaBuilder())->components();

        return array_merge($paginationComponents, [
            // Common Response Schemas
            'SuccessResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => [
                        'type' => 'boolean',
                        'example' => true
                    ],
                    'message' => [
                        'type' => 'string',
                        'example' => 'Operation completed successfully'
                    ],
                    'data' => [
                        'type' => 'object',
                        'additionalProperties' => true
                    ]
                ],
                'required' => ['success', 'message']
            ],

            'Error' => [
                'type' => 'object',
                'properties' => [
                   'success' => [
                        'type' => 'boolean',
                        'default' => false,
                        'example' => false
                    ],
                    'message' => [
                        'type' => 'string'
                    ],
                    'data' => [
                        'type' => 'object',
                        'additionalProperties' => true
                    ]
                ],
                'required' => ['success', 'message', 'data']
            ],

            'ErrorResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean', 'example' => false],
                    'message' => ['type' => 'string', 'example' => 'Resource not found'],
                    'error' => [
                        'type' => 'object',
                        'properties' => [
                            'code' => ['type' => 'integer', 'example' => 404],
                            'error_code' => [
                                'type' => 'string',
                                'enum' => [
                                    'BAD_REQUEST',
                                    'UNAUTHORIZED',
                                    'FORBIDDEN',
                                    'NOT_FOUND',
                                    'METHOD_NOT_ALLOWED',
                                    'CONFLICT',
                                    'UNPROCESSABLE_ENTITY',
                                    'TOO_MANY_REQUESTS',
                                    'INTERNAL_SERVER_ERROR',
                                    'SERVICE_UNAVAILABLE',
                                    'GATEWAY_TIMEOUT',
                                ],
                                'example' => 'NOT_FOUND',
                            ],
                            'timestamp' => [
                                'type' => 'string',
                                'format' => 'date-time',
                                'description' => 'ISO 8601 datetime when the error occurred.',
                            ],
                            'request_id' => [
                                'type' => 'string',
                                'example' => 'req_abc123',
                                'description' => 'Correlation identifier for tracing this request in logs.',
                            ],
                        ],
                        'required' => ['code', 'error_code', 'timestamp', 'request_id'],
                    ],
                ],
                'required' => ['success', 'message', 'error'],
            ],

            'WebhookEnvelope' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string', 'example' => 'wh_evt_abc123'],
                    'event' => ['type' => 'string', 'example' => 'user.created'],
                    'created_at' => ['type' => 'string', 'format' => 'date-time'],
                    'data' => ['type' => 'object'],
                ],
                'required' => ['id', 'event', 'created_at', 'data'],
            ],

            'ValidationErrorResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => [
                        'type' => 'boolean',
                        'example' => false
                    ],
                    'message' => [
                        'type' => 'string',
                        'example' => 'Validation failed'
                    ],
                    'errors' => [
                        'type' => 'object',
                        'additionalProperties' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'string'
                            ]
                        ]
                    ]
                ],
                'required' => ['success', 'message', 'errors']
            ],

            // Authentication Schemas
            'LoginRequest' => [
                'type' => 'object',
                'required' => ['username', 'password'],
                'properties' => [
                    'username' => [
                        'type' => 'string',
                        'description' => 'Username or email'
                    ],
                    'password' => [
                        'type' => 'string',
                        'format' => 'password',
                        'description' => 'User password'
                    ],
                    'remember_me' => [
                        'type' => 'boolean',
                        'description' => 'Keep user logged in',
                        'default' => false
                    ]
                ]
            ],

            'LoginResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => [
                        'type' => 'boolean'
                    ],
                    'message' => [
                        'type' => 'string'
                    ],
                    'data' => [
                        'type' => 'object',
                        'properties' => [
                            'access_token' => [
                                'type' => 'string',
                                'description' => 'JWT access token'
                            ],
                            'refresh_token' => [
                                'type' => 'string',
                                'description' => 'JWT refresh token'
                            ],
                            'token_type' => [
                                'type' => 'string',
                                'example' => 'Bearer'
                            ],
                            'expires_in' => [
                                'type' => 'integer',
                                'description' => 'Token expiration time in seconds'
                            ],
                            'user' => [
                                'type' => 'object',
                                'properties' => [
                                    'id' => [
                                        'type' => 'string',
                                        'description' => 'User unique identifier'
                                    ],
                                    'email' => [
                                        'type' => 'string',
                                        'format' => 'email',
                                        'description' => 'Email address'
                                    ],
                                    'email_verified' => [
                                        'type' => 'boolean',
                                        'description' => 'Email verification status'
                                    ],
                                    'username' => [
                                        'type' => 'string',
                                        'description' => 'Username'
                                    ],
                                    'name' => [
                                        'type' => 'string',
                                        'description' => 'Full name'
                                    ],
                                    'given_name' => [
                                        'type' => 'string',
                                        'description' => 'First name'
                                    ],
                                    'family_name' => [
                                        'type' => 'string',
                                        'description' => 'Last name'
                                    ],
                                    'picture' => [
                                        'type' => 'string',
                                        'description' => 'Profile image URL'
                                    ],
                                    'locale' => [
                                        'type' => 'string',
                                        'description' => 'User locale (e.g., en-US)'
                                    ],
                                    'updated_at' => [
                                        'type' => 'integer',
                                        'description' => 'Last update timestamp (Unix epoch)'
                                    ]
                                ]
                            ]
                        ]
                    ]
                ]
            ],

            'RefreshTokenRequest' => [
                'type' => 'object',
                'required' => ['refresh_token'],
                'properties' => [
                    'refresh_token' => [
                        'type' => 'string',
                        'description' => 'The refresh token to exchange for new tokens'
                    ]
                ]
            ],

            // User Management Schemas
            'User' => [
                'type' => 'object',
                'properties' => [
                    'uuid' => [
                        'type' => 'string',
                        'format' => 'uuid',
                        'description' => 'Unique user identifier'
                    ],
                    'username' => [
                        'type' => 'string',
                        'description' => 'User username'
                    ],
                    'email' => [
                        'type' => 'string',
                        'format' => 'email',
                        'description' => 'User email address'
                    ],
                    'status' => [
                        'type' => 'string',
                        'enum' => ['active', 'inactive', 'suspended'],
                        'description' => 'User account status'
                    ],
                    'created_at' => [
                        'type' => 'string',
                        'format' => 'date-time',
                        'description' => 'Account creation timestamp'
                    ],
                    'updated_at' => [
                        'type' => 'string',
                        'format' => 'date-time',
                        'description' => 'Last update timestamp'
                    ]
                ]
            ],

            'CreateUserRequest' => [
                'type' => 'object',
                'required' => ['username', 'email', 'password'],
                'properties' => [
                    'username' => [
                        'type' => 'string',
                        'description' => 'Unique username'
                    ],
                    'email' => [
                        'type' => 'string',
                        'format' => 'email',
                        'description' => 'User email address'
                    ],
                    'password' => [
                        'type' => 'string',
                        'format' => 'password',
                        'description' => 'User password'
                    ]
                ]
            ],

            'UpdateUserRequest' => [
                'type' => 'object',
                'properties' => [
                    'email' => [
                        'type' => 'string',
                        'format' => 'email',
                        'description' => 'New email address'
                    ],
                    'status' => [
                        'type' => 'string',
                        'enum' => ['active', 'inactive', 'suspended'],
                        'description' => 'New account status'
                    ]
                ]
            ],

            // Health Check Schemas
            'HealthCheckResponse' => [
                'type' => 'object',
                'properties' => [
                    'status' => [
                        'type' => 'string',
                        'enum' => ['healthy', 'unhealthy'],
                        'description' => 'Overall system health status'
                    ],
                    'timestamp' => [
                        'type' => 'string',
                        'format' => 'date-time',
                        'description' => 'Health check timestamp'
                    ],
                    'services' => [
                        'type' => 'object',
                        'properties' => [
                            'database' => [
                                '$ref' => '#/components/schemas/ServiceHealth'
                            ],
                            'cache' => [
                                '$ref' => '#/components/schemas/ServiceHealth'
                            ],
                            'queue' => [
                                '$ref' => '#/components/schemas/ServiceHealth'
                            ]
                        ]
                    ]
                ]
            ],

            'ServiceHealth' => [
                'type' => 'object',
                'properties' => [
                    'status' => [
                        'type' => 'string',
                        'enum' => ['up', 'down'],
                        'description' => 'Service availability status'
                    ],
                    'latency' => [
                        'type' => 'number',
                        'description' => 'Response time in milliseconds'
                    ],
                    'message' => [
                        'type' => 'string',
                        'description' => 'Additional status information'
                    ]
                ]
            ],

            // Extension Schemas
            'Extension' => [
                'type' => 'object',
                'properties' => [
                    'name' => [
                        'type' => 'string',
                        'description' => 'Extension name'
                    ],
                    'version' => [
                        'type' => 'string',
                        'description' => 'Extension version'
                    ],
                    'status' => [
                        'type' => 'string',
                        'enum' => ['enabled', 'disabled'],
                        'description' => 'Extension status'
                    ],
                    'type' => [
                        'type' => 'string',
                        'enum' => ['core', 'optional'],
                        'description' => 'Extension type'
                    ],
                    'description' => [
                        'type' => 'string',
                        'description' => 'Extension description'
                    ],
                    'dependencies' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'string'
                        ],
                        'description' => 'Required dependencies'
                    ]
                ]
            ],

            'ExtensionListResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => [
                        'type' => 'boolean'
                    ],
                    'data' => [
                        'type' => 'array',
                        'items' => [
                            '$ref' => '#/components/schemas/Extension'
                        ]
                    ]
                ]
            ],

            // Notification Schemas
            'Notification' => [
                'type' => 'object',
                'properties' => [
                    'id' => [
                        'type' => 'integer',
                        'description' => 'Notification ID'
                    ],
                    'type' => [
                        'type' => 'string',
                        'description' => 'Notification type'
                    ],
                    'notifiable_type' => [
                        'type' => 'string',
                        'description' => 'Type of entity being notified'
                    ],
                    'notifiable_id' => [
                        'type' => 'string',
                        'description' => 'ID of entity being notified'
                    ],
                    'data' => [
                        'type' => 'object',
                        'description' => 'Notification payload'
                    ],
                    'read_at' => array_merge(
                        $this->createTypeWithFormat('string', 'date-time', true),
                        ['description' => 'When notification was read']
                    ),
                    'created_at' => [
                        'type' => 'string',
                        'format' => 'date-time',
                        'description' => 'When notification was created'
                    ]
                ]
            ],

            'NotificationListResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => [
                        'type' => 'boolean'
                    ],
                    'data' => [
                        'type' => 'array',
                        'items' => [
                            '$ref' => '#/components/schemas/Notification'
                        ]
                    ],
                    'meta' => [
                        '$ref' => '#/components/schemas/PaginationMeta'
                    ]
                ]
            ],

            // File Upload Schemas
            'FileUploadRequest' => [
                'type' => 'object',
                'required' => ['file'],
                'properties' => [
                    'file' => [
                        'type' => 'string',
                        'format' => 'binary',
                        'description' => 'The file to upload'
                    ]
                ]
            ],

            'FileUploadResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => [
                        'type' => 'boolean'
                    ],
                    'data' => [
                        'type' => 'object',
                        'properties' => [
                            'filename' => [
                                'type' => 'string',
                                'description' => 'Uploaded file name'
                            ],
                            'size' => [
                                'type' => 'integer',
                                'description' => 'File size in bytes'
                            ],
                            'mime_type' => [
                                'type' => 'string',
                                'description' => 'File MIME type'
                            ],
                            'url' => [
                                'type' => 'string',
                                'description' => 'File access URL'
                            ]
                        ]
                    ]
                ]
            ]
        ]);
    }

    /**
     * Generate API tags
     *
     * Creates OpenAPI tags for grouping endpoints.
     *
     * @return array<int, array{name: string, description: string}> Generated tags
     */
    private function generateTags(): array
    {
        $tags = [];
        foreach ($this->paths as $methods) {
            foreach ($methods as $operation) {
                if (isset($operation['tags'])) {
                    foreach ($operation['tags'] as $tag) {
                        if (!isset($tags[$tag])) {
                            $tags[$tag] = [
                                'name' => $tag,
                                'description' => "Operations related to {$tag}"
                            ];
                        }
                    }
                }
            }
        }

        // Merge extension tags with auto-generated tags
        $allTags = array_merge($tags, $this->extensionTags);

        // Sort tags alphabetically by name
        usort($allTags, fn($a, $b) => strcasecmp($a['name'], $b['name']));

        return $allTags;
    }
}
