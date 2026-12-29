<?php

declare(strict_types=1);

namespace PhpOpcua\Cli;

/**
 * Finds the DataTypes a NodeSet2.xml file takes from other specifications.
 *
 * The standard namespace is built in ({@see StandardDataTypes}); the others are read from the NodeSet2.xml files of
 * the given directories, and only when they are needed.
 */
class NodeSetLibrary
{
    private const HEADER_BYTES = 65536;

    /** @var ?array<string, list<string>> Files by the URI of the models they define. */
    private ?array $files = null;

    /** @var array<string, list<NodeSetParser>> */
    private array $parsers = [];

    /**
     * @param string[] $directories Directories to search, subdirectories included for the first level.
     */
    public function __construct(private readonly array $directories = [])
    {
    }

    /**
     * @param string $id Key as returned by {@see NodeSetParser::absoluteId()}.
     * @return ?array<string, mixed>
     */
    public function findType(string $id): ?array
    {
        if (str_starts_with($id, NodeSetParser::STANDARD_URI . '|')) {
            return StandardDataTypes::find(substr($id, strlen(NodeSetParser::STANDARD_URI) + 1));
        }

        foreach ($this->parsersFor($id) as $parser) {
            $type = $parser->getTypeDefinitions()[$id] ?? null;
            if ($type !== null) {
                return $type;
            }
        }

        return null;
    }

    /**
     * @param string $id Key as returned by {@see NodeSetParser::absoluteId()}.
     * @return ?array<array{name: string, value: int}>
     */
    public function findEnumValues(string $id): ?array
    {
        if (str_starts_with($id, NodeSetParser::STANDARD_URI . '|')) {
            return StandardDataTypes::enumValues(substr($id, strlen(NodeSetParser::STANDARD_URI) + 1));
        }

        foreach ($this->parsersFor($id) as $parser) {
            foreach ($parser->getEnumerations() as $nodeId => $enum) {
                if ($parser->absoluteId($nodeId) === $id) {
                    return $enum['values'];
                }
            }
        }

        return null;
    }

    /**
     * @param string $id
     * @return list<NodeSetParser>
     */
    private function parsersFor(string $id): array
    {
        $uri = substr($id, 0, (int) strpos($id, '|'));

        return $this->parsers[$uri] ??= array_map(
            static fn (string $file): NodeSetParser => (new NodeSetParser())->parse($file),
            $this->files()[$uri] ?? [],
        );
    }

    /**
     * @return array<string, list<string>>
     */
    private function files(): array
    {
        if ($this->files !== null) {
            return $this->files;
        }

        $this->files = [];
        foreach ($this->directories as $directory) {
            foreach (['/*.xml', '/*/*.xml'] as $pattern) {
                foreach (glob($directory . $pattern) ?: [] as $file) {
                    $header = (string) file_get_contents($file, length: self::HEADER_BYTES);
                    preg_match_all('/<(?:\w+:)?Model\s[^>]*?ModelUri="([^"]+)"/', $header, $match);
                    foreach (array_unique($match[1]) as $uri) {
                        $this->files[$uri][] = $file;
                    }
                }
            }
        }

        return $this->files;
    }
}
