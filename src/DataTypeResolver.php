<?php

declare(strict_types=1);

namespace PhpOpcua\Cli;

/**
 * Works out how every structure of a NodeSet2.xml file is encoded.
 *
 * Follows the DataType hierarchy to the built-in types, adds the inherited fields, and collects the structures and
 * enumerations of other specifications that the file needs. A structure that cannot be resolved is reported and
 * left out, because a wrong codec would return wrong values.
 *
 * @phpstan-type Codec array{kind: 'builtin'|'enum'|'structure', type: int|string}
 * @phpstan-type ResolvedField array{name: string, dataType: string, valueRank: int, isOptional: bool, codec: Codec}
 * @phpstan-type ResolvedStructure array{className: string, encodingId: ?string, isUnion: bool, isRecursive: bool, fields: list<ResolvedField>}
 */
class DataTypeResolver
{
    private const STANDARD = NodeSetParser::STANDARD_URI . '|';

    private const EXTENSION_OBJECT = 22;

    private const VARIANT = 24;

    private const NUMBER = 26;

    private const UINTEGER = 28;

    private const ENUMERATION = 29;

    private const MAX_OPTIONAL_FIELDS = 32;

    /** @var array<string, array<string, mixed>> */
    private array $own;

    /** @var array<string, string> */
    private array $structureNames = [];

    /** @var array<string, string> */
    private array $enumNames = [];

    /** @var array<string, array{name: string, values: array<array{name: string, value: int}>}> */
    private array $foreignEnums = [];

    /** @var array<string, array<string, true>> Structures nested in each structure. */
    private array $nested = [];

    /** @var array<string, string> Reasons why a structure is left out. */
    private array $problems = [];

    /** @var string[] */
    private array $queue = [];

    /**
     * @param NodeSetParser $parser The parsed file.
     * @param NodeSetLibrary $library Where the other specifications are looked up.
     */
    public function __construct(private readonly NodeSetParser $parser, private readonly NodeSetLibrary $library)
    {
        $this->own = $parser->getTypeDefinitions();
    }

    /**
     * @param array<string, string> $enumClasses Enum class names of the file, by NodeId.
     * @return array{structures: list<ResolvedStructure>, enums: array<string, array{name: string, values: array<array{name: string, value: int}>}>, problems: array<string, string>}
     */
    public function resolve(array $enumClasses): array
    {
        foreach ($enumClasses as $nodeId => $className) {
            $this->enumNames[$this->parser->absoluteId($nodeId)] = $className;
        }

        foreach ($this->own as $id => $type) {
            $builtin = $this->builtinOf($id);
            if ($builtin === null && ! isset($this->enumNames[$id])) {
                $this->structureName($id);
                $this->problems[$id] = 'the type it derives from is unknown';
            }

            if ($builtin === self::EXTENSION_OBJECT && ! $type['abstract'] && $id !== self::STANDARD . 'i=22') {
                $this->structureName($id);
            }
        }

        $structures = [];
        while (($id = array_shift($this->queue)) !== null) {
            $structures[$id] = $this->resolveStructure($id);
        }

        foreach (array_keys($structures) as $id) {
            $structures[$id]['isRecursive'] = $this->containsItself($id);
        }

        $this->propagateProblems();

        $problems = [];
        foreach ($this->problems as $id => $problem) {
            $problems[$structures[$id]['className']] = $problem;
        }

        return [
            'structures' => array_values(array_diff_key($structures, $this->problems)),
            'enums' => $this->foreignEnums,
            'problems' => $problems,
        ];
    }

    /**
     * @param string $id
     * @return ResolvedStructure
     */
    private function resolveStructure(string $id): array
    {
        $type = $this->find($id);
        $fields = [];
        $usedNames = ['SwitchField' => true];
        $optional = 0;

        foreach ($this->fieldsOf($id) as $field) {
            $name = $field['name'];
            for ($i = 2; isset($usedNames[$field['name']]); $i++) {
                $field['name'] = "{$name}_{$i}";
            }
            $usedNames[$field['name']] = true;

            if ($field['valueRank'] > 1) {
                $this->problems[$id] ??= "field {$name} is a multidimensional array";
            }

            $optional += $field['isOptional'] ? 1 : 0;
            $field['codec'] = $this->codecFor($id, $field);
            $fields[] = $field;
        }

        if ($optional > self::MAX_OPTIONAL_FIELDS) {
            $this->problems[$id] ??= 'it has more than ' . self::MAX_OPTIONAL_FIELDS . ' optional fields';
        }

        return [
            'className' => $this->structureNames[$id],
            'encodingId' => isset($this->own[$id]) ? $type['encodingId'] : null,
            'isUnion' => $this->isUnion($id),
            'isRecursive' => false,
            'fields' => $fields,
        ];
    }

    /**
     * @param string $structure
     * @param array{name: string, dataType: string, allowSubTypes: bool} $field
     * @return Codec
     */
    private function codecFor(string $structure, array $field): array
    {
        $id = $field['dataType'];
        $builtin = $this->builtinOf($id);

        if ($builtin === null) {
            $this->problems[$structure] ??= "the type of field {$field['name']} is unknown ({$id})";

            return ['kind' => 'builtin', 'type' => self::EXTENSION_OBJECT];
        }

        if ($builtin === self::ENUMERATION) {
            $className = $this->enumName($id);

            return $className !== null
                ? ['kind' => 'enum', 'type' => $className]
                : ['kind' => 'builtin', 'type' => 6];
        }

        if ($builtin >= self::NUMBER && $builtin <= self::UINTEGER) {
            return ['kind' => 'builtin', 'type' => self::VARIANT];
        }

        if ($builtin !== self::EXTENSION_OBJECT) {
            return ['kind' => 'builtin', 'type' => $builtin];
        }

        if ($id === self::STANDARD . 'i=22' || $field['allowSubTypes'] || $this->find($id)['abstract']) {
            return ['kind' => 'builtin', 'type' => self::EXTENSION_OBJECT];
        }

        $this->nested[$structure][$id] = true;

        return ['kind' => 'structure', 'type' => $this->structureName($id)];
    }

    /**
     * Inherited fields come first, as they do on the wire. A subtype without a definition only has those.
     *
     * @param string $id
     * @return list<array{name: string, dataType: string, valueRank: int, isOptional: bool, allowSubTypes: bool}>
     */
    private function fieldsOf(string $id): array
    {
        $fields = [];
        $defined = false;
        foreach ($this->hierarchy($id) as $ancestor) {
            if ($ancestor === self::STANDARD . 'i=22') {
                break;
            }

            $type = $this->find($ancestor);
            if ($type === null) {
                break;
            }
            $defined = $defined || $type['defined'];
            $fields = [...$type['fields'], ...$fields];
        }

        if (! $defined) {
            $this->problems[$id] ??= 'its definition is not in the file';
        }

        return $fields;
    }

    private function isUnion(string $id): bool
    {
        foreach ($this->hierarchy($id) as $ancestor) {
            if ($ancestor === self::STANDARD . 'i=12756' || ($this->find($ancestor)['union'] ?? false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Numeric id of the standard type that decides the encoding of a DataType.
     *
     * @param string $id
     * @return ?int Null when the hierarchy does not reach a standard type.
     */
    private function builtinOf(string $id): ?int
    {
        foreach ($this->hierarchy($id) as $ancestor) {
            if (preg_match('/^i=(\d+)$/', substr($ancestor, strlen(self::STANDARD)), $match) === 1
                && str_starts_with($ancestor, self::STANDARD)
                && (int) $match[1] >= 1 && (int) $match[1] <= self::ENUMERATION
            ) {
                return (int) $match[1];
            }
        }

        return null;
    }

    /**
     * @param string $id
     * @return list<string> The type and its ancestors, closest first.
     */
    private function hierarchy(string $id): array
    {
        $chain = [];
        for ($next = $id; $next !== null && ! in_array($next, $chain, true); $next = $this->find($next)['base'] ?? null) {
            $chain[] = $next;
        }

        return $chain;
    }

    /**
     * @param string $id
     * @return ?array<string, mixed>
     */
    private function find(string $id): ?array
    {
        return $this->own[$id] ?? $this->library->findType($id);
    }

    private function structureName(string $id): string
    {
        if (! isset($this->structureNames[$id])) {
            $this->structureNames[$id] = $this->uniqueName($id, $this->structureNames);
            $this->queue[] = $id;
        }

        return $this->structureNames[$id];
    }

    private function enumName(string $id): ?string
    {
        if (isset($this->enumNames[$id])) {
            return $this->enumNames[$id];
        }

        $values = isset($this->own[$id]) ? null : $this->library->findEnumValues($id);
        if ($values === null) {
            return null;
        }

        $this->enumNames[$id] = $this->uniqueName($id, $this->enumNames);
        $this->foreignEnums[$this->enumNames[$id]] = ['name' => $this->enumNames[$id], 'values' => $values];

        return $this->enumNames[$id];
    }

    /**
     * @param string $id
     * @param array<string, string> $taken
     * @return string
     */
    private function uniqueName(string $id, array $taken): string
    {
        $taken = array_map('strtolower', $taken);
        $name = PhpName::forClass($this->find($id)['name']);

        $unique = $name;
        for ($i = 2; in_array(strtolower($unique), $taken, true); $i++) {
            $unique = "{$name}_{$i}";
        }

        return $unique;
    }

    /**
     * Decoding such a structure nests as deep as the received bytes ask for, so its codec needs a limit.
     */
    private function containsItself(string $id): bool
    {
        $seen = [];
        $pending = array_keys($this->nested[$id] ?? []);
        while (($next = array_pop($pending)) !== null) {
            if ($next === $id) {
                return true;
            }

            if (! isset($seen[$next])) {
                $seen[$next] = true;
                $pending = [...$pending, ...array_keys($this->nested[$next] ?? [])];
            }
        }

        return false;
    }

    private function propagateProblems(): void
    {
        do {
            $found = false;
            foreach ($this->nested as $id => $children) {
                $broken = array_key_first(array_intersect_key($children, $this->problems));
                if ($broken !== null && ! isset($this->problems[$id])) {
                    $this->problems[$id] = "it contains {$this->structureNames[$broken]}, which cannot be generated";
                    $found = true;
                }
            }
        } while ($found);
    }
}
