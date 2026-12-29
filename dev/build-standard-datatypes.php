<?php

declare(strict_types=1);

/**
 * Rebuilds src/StandardDataTypes.php from the standard nodeset of the OPC Foundation.
 *
 * Usage: php dev/build-standard-datatypes.php <UA-Nodeset>/Schema/Opc.Ua.NodeSet2.xml
 */

use PhpOpcua\Cli\NodeSetParser;

require __DIR__ . '/../vendor/autoload.php';

$parser = (new NodeSetParser())->parse($argv[1] ?? exit("Usage: php dev/build-standard-datatypes.php <Opc.Ua.NodeSet2.xml>\n"));
$prefix = NodeSetParser::STANDARD_URI . '|';
$short = static fn (string $id): string => substr($id, strlen($prefix));

$types = [];
foreach ($parser->getTypeDefinitions() as $id => $type) {
    $flags = ($type['abstract'] ? 'a' : '') . ($type['union'] ? 'u' : '') . ($type['optionSet'] ? 'o' : '') . ($type['defined'] ? 'd' : '');
    $fields = [];
    foreach ($type['fields'] as $field) {
        $fields[] = [
            $field['name'],
            $short($field['dataType']),
            $field['valueRank'],
            ($field['isOptional'] ? 'o' : '') . ($field['allowSubTypes'] ? 's' : ''),
        ];
    }
    $types[$short($id)] = [$type['name'], $type['base'] === null ? null : $short($type['base']), $flags, $fields];
}
uksort($types, 'strnatcmp');

$enums = [];
foreach ($parser->getEnumerations() as $id => $enum) {
    if (! $parser->getTypeDefinitions()[$prefix . $id]['optionSet']) {
        $enums[$id] = array_column($enum['values'], 'value', 'name');
    }
}
uksort($enums, 'strnatcmp');

$export = static function (mixed $value) use (&$export): string {
    if (! is_array($value)) {
        return $value === null ? 'null' : var_export($value, true);
    }
    $items = [];
    foreach ($value as $key => $item) {
        $items[] = (array_is_list($value) ? '' : var_export($key, true) . ' => ') . $export($item);
    }

    return '[' . implode(', ', $items) . ']';
};
$lines = static function (array $entries) use ($export): string {
    $code = '';
    foreach ($entries as $id => $entry) {
        $code .= '        ' . var_export((string) $id, true) . ' => ' . $export($entry) . ",\n";
    }

    return $code;
};

file_put_contents(__DIR__ . '/../src/StandardDataTypes.php', <<<PHP_CODE
<?php

declare(strict_types=1);

namespace PhpOpcua\\Cli;

/**
 * DataTypes of the standard OPC UA namespace, built by dev/build-standard-datatypes.php.
 *
 * Derived from Opc.Ua.NodeSet2.xml, Copyright (c) OPC Foundation, MIT License.
 *
 * @generated
 */
final class StandardDataTypes
{
    /** Name, base type, flags (a: abstract, u: union, o: option set, d: has a definition), fields (name, type, value rank, o: optional, s: allows subtypes). */
    private const TYPES = [
{$lines($types)}    ];

    private const ENUMS = [
{$lines($enums)}    ];

    /**
     * @param string \$nodeId NodeId in the standard namespace, for example `i=887`.
     * @return ?array{name: string, base: ?string, abstract: bool, union: bool, optionSet: bool, defined: bool, encodingId: null, fields: array<array{name: string, dataType: string, valueRank: int, isOptional: bool, allowSubTypes: bool}>}
     */
    public static function find(string \$nodeId): ?array
    {
        if (! isset(self::TYPES[\$nodeId])) {
            return null;
        }

        [\$name, \$base, \$flags, \$fields] = self::TYPES[\$nodeId];

        return [
            'name' => \$name,
            'base' => \$base === null ? null : NodeSetParser::STANDARD_URI . '|' . \$base,
            'abstract' => str_contains(\$flags, 'a'),
            'union' => str_contains(\$flags, 'u'),
            'optionSet' => str_contains(\$flags, 'o'),
            'defined' => str_contains(\$flags, 'd'),
            'encodingId' => null,
            'fields' => array_map(static fn (array \$field): array => [
                'name' => \$field[0],
                'dataType' => NodeSetParser::STANDARD_URI . '|' . \$field[1],
                'valueRank' => \$field[2],
                'isOptional' => str_contains(\$field[3], 'o'),
                'allowSubTypes' => str_contains(\$field[3], 's'),
            ], \$fields),
        ];
    }

    /**
     * @param string \$nodeId
     * @return ?array<array{name: string, value: int}>
     */
    public static function enumValues(string \$nodeId): ?array
    {
        if (! isset(self::ENUMS[\$nodeId])) {
            return null;
        }

        \$values = [];
        foreach (self::ENUMS[\$nodeId] as \$name => \$value) {
            \$values[] = ['name' => (string) \$name, 'value' => \$value];
        }

        return \$values;
    }
}

PHP_CODE);

echo count($types) . ' types, ' . count($enums) . " enumerations\n";
