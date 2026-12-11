<?php

declare(strict_types=1);

namespace Glueful\Support\FieldSelection\Parsers;

use Glueful\Support\FieldSelection\{FieldNode, FieldTree};

final class RestProjectionParser
{
    /**
     * Parse REST style:
     *   ?fields=*,id,name,posts.title
     *   &expand=posts,posts.comments,profile
     * Also supports dotted child paths inside fields (treated as nested nodes).
     *
     * @param string|null $fieldsCsv
     * @param string|null $expandCsv
     */
    public function parse(?string $fieldsCsv, ?string $expandCsv): FieldTree
    {
        if ($fieldsCsv === null && $expandCsv === null) {
            return FieldTree::empty();
        }

        $root = [];

        foreach ([$fieldsCsv, $expandCsv] as $csv) {
            if ($csv === null) {
                continue;
            }
            SelectionSyntax::assertBalanced($csv);
            foreach ($this->splitFields($csv) as $token) {
                $t = trim($token);
                if ($t === '') {
                    continue;
                }
                if ($t === '*') { // register wildcard marker at root
                    if (!isset($root['*'])) {
                        $root['*'] = new FieldNode('*');
                    }
                    continue;
                }
                $this->addAdvancedPath($t, $root);
            }
        }

        return FieldTree::fromRoots($root);
    }

    /**
     * Parse advanced field syntax and add to root tree
     * Supports:
     * - Aliases: name:full_name
     * - Computed fields: @post_count
     * - Transformations: created_at:format(Y-m-d)
     * - Conditional fields: email:if(public)
     *
     * @param array<string, FieldNode> $root
     */
    private function addAdvancedPath(string $token, array &$root): void
    {
        // Check for computed field (@field_name)
        if (str_starts_with($token, '@')) {
            $fieldName = substr($token, 1);
            $root[$fieldName] = new FieldNode($fieldName, [], null, null, true);
            return;
        }

        // Parse field:transformation or field:alias syntax
        if (str_contains($token, ':')) {
            $parts = explode(':', $token);
            $fieldPath = trim($parts[0]);

            $alias = null;
            $transformation = null;
            $condition = null;

            // Process directives from left to right
            for ($i = 1; $i < count($parts); $i++) {
                $directive = trim($parts[$i]);

                // Parse conditional fields: if(condition)
                if (preg_match('/^if\(([^)]+)\)$/', $directive, $matches) === 1) {
                    $condition = $matches[1];
                    continue;
                }

                // Parse transformations: function(params)
                if (preg_match('/^(\w+)\(([^)]*)\)$/', $directive, $matches) === 1) {
                    $transformation = $directive;
                    continue;
                }

                // Check if it's a known transformation function without params
                if (in_array($directive, ['uppercase', 'lowercase', 'reverse'], true)) {
                    $transformation = $directive;
                    continue;
                }

                // Otherwise, treat as alias (first non-function directive)
                if ($alias === null) {
                    $alias = $directive;
                }
            }

            $this->addPathWithOptions($fieldPath, $root, $alias, $transformation, false, $condition);
            return;
        }

        // Regular field path
        $this->addPathWithOptions($token, $root);
    }

    /**
     * Add a path with advanced options
     *
     * @param array<string, FieldNode> $root
     */
    private function addPathWithOptions(
        string $path,
        array &$root,
        ?string $alias = null,
        ?string $transformation = null,
        bool $isComputed = false,
        ?string $condition = null
    ): void {
        $parts = array_values(array_filter(explode('.', trim($path)), fn($p) => $p !== ''));
        if ($parts === []) {
            return;
        }

        $leaf = new FieldNode(
            $parts[count($parts) - 1],
            [],
            $alias,
            $transformation,
            $isComputed,
            $condition
        );
        $root = $this->insertPath($root, $parts, $leaf);
    }

    /**
     * Insert a dotted path into a node map, returning the new map.
     *
     * FieldNode is immutable, so each level on the path is rebuilt with its new children.
     * Selections combine as a union in which a field selected whole stays whole:
     * `author,author.name` and `author.name,author` both keep `author` whole.
     *
     * @param array<string, FieldNode> $nodes
     * @param list<string> $parts
     * @return array<string, FieldNode>
     */
    private function insertPath(array $nodes, array $parts, FieldNode $leaf): array
    {
        $part = $parts[0];
        $rest = array_slice($parts, 1);
        $existing = $nodes[$part] ?? null;

        if ($rest === []) {
            // Selecting the field whole: replaces a narrowed selection, keeps an earlier whole one.
            if ($existing === null || $existing->children() !== []) {
                $nodes[$part] = $leaf;
            }
            return $nodes;
        }

        if ($existing !== null && $existing->children() === []) {
            // Already selected whole; a narrower path adds nothing.
            return $nodes;
        }

        if ($existing === null) {
            $nodes[$part] = new FieldNode($part, $this->insertPath([], $rest, $leaf));
            return $nodes;
        }

        $nodes[$part] = new FieldNode(
            $part,
            $this->insertPath($existing->children(), $rest, $leaf),
            $existing->alias,
            $existing->transformation,
            $existing->isComputed,
            $existing->condition
        );
        return $nodes;
    }

    /**
     * Split fields string respecting parentheses
     * @return array<string>
     */
    private function splitFields(string $csv): array
    {
        $fields = [];
        $current = '';
        $depth = 0;
        $length = strlen($csv);

        for ($i = 0; $i < $length; $i++) {
            $char = $csv[$i];

            if ($char === '(') {
                $depth++;
                $current .= $char;
            } elseif ($char === ')') {
                $depth--;
                $current .= $char;
            } elseif ($char === ',' && $depth === 0) {
                // Only split on commas outside parentheses
                if (trim($current) !== '') {
                    $fields[] = trim($current);
                }
                $current = '';
            } else {
                $current .= $char;
            }
        }

        // Add the final field
        if (trim($current) !== '') {
            $fields[] = trim($current);
        }

        return $fields;
    }
}
