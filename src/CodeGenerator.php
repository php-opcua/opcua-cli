<?php

declare(strict_types=1);

namespace PhpOpcua\Cli;

/**
 * Generates PHP class files from parsed NodeSet2.xml data.
 */
class CodeGenerator
{
    /** Decoder and encoder method suffix, and PHP type, of the built-in types. A leading `?` marks the types that can be null on the wire. */
    private const BUILTIN_TYPES = [
        1 => ['Boolean', 'bool'],
        2 => ['SByte', 'int'],
        3 => ['Byte', 'int'],
        4 => ['Int16', 'int'],
        5 => ['UInt16', 'int'],
        6 => ['Int32', 'int'],
        7 => ['UInt32', 'int'],
        8 => ['Int64', 'int'],
        9 => ['UInt64', 'int'],
        10 => ['Float', 'float'],
        11 => ['Double', 'float'],
        12 => ['String', '?string'],
        13 => ['DateTime', '?\\DateTimeImmutable'],
        14 => ['Guid', 'string'],
        15 => ['ByteString', '?string'],
        16 => ['String', '?string'],
        17 => ['NodeId', 'NodeId'],
        18 => ['ExpandedNodeId', 'NodeId'],
        19 => ['UInt32', 'int'],
        20 => ['QualifiedName', 'QualifiedName'],
        21 => ['LocalizedText', 'LocalizedText'],
        22 => ['ExtensionObject', 'ExtensionObject'],
        23 => ['DataValue', 'DataValue'],
        24 => ['Variant', 'Variant'],
        25 => ['DiagnosticInfo', 'array'],
    ];

    private const DIAGNOSTIC_INFO = 25;

    private const ARRAY_HELPERS = <<<'HELPERS'

            private function readArray(BinaryDecoder $decoder, callable $readItem): array
            {
                $count = $decoder->readInt32();
                if ($count > $decoder->getRemainingLength()) {
                    throw new EncodingException("Array of {$count} elements is longer than the data.");
                }

                $items = [];
                for ($i = 0; $i < $count; $i++) {
                    $items[] = $readItem();
                }

                return $items;
            }

            private function writeArray(BinaryEncoder $encoder, array $items, callable $writeItem): void
            {
                $encoder->writeInt32(count($items));
                foreach ($items as $item) {
                    $writeItem($item);
                }
            }

        HELPERS;

    private const NESTING_GUARD = <<<'BODY'
                if (++self::$depth > self::MAX_NESTING_DEPTH) {
                    self::$depth--;

                    throw new EncodingException('Structure nested more than ' . self::MAX_NESTING_DEPTH . ' levels.');
                }

                try {
                    return $this->decodeFields($decoder);
                } finally {
                    self::$depth--;
                }

        BODY;

    private const DIAGNOSTIC_INFO_HELPER = <<<'HELPERS'

            private function writeDiagnosticInfo(BinaryEncoder $encoder, array $info): void
            {
                if ($info !== []) {
                    throw new EncodingException('Encoding a DiagnosticInfo is not supported.');
                }

                $encoder->writeByte(0);
            }

        HELPERS;

    /**
     * Generate a PHP class with NodeId string constants.
     *
     * @param string $className The class name.
     * @param array<string, array{nodeId: string, browseName: string, displayName: string, type: string}> $nodes Parsed nodes.
     * @param string $namespace The PHP namespace.
     * @return string The generated PHP code.
     */
    public function generateNodeIdClass(string $className, array $nodes, string $namespace): string
    {
        $constants = '';
        $usedNames = [];
        foreach ($nodes as $node) {
            $constName = PhpName::forConstant($node['browseName']);
            if (isset($usedNames[$constName])) {
                $usedNames[$constName]++;
                $constName .= '_' . $usedNames[$constName];
            } else {
                $usedNames[$constName] = 1;
            }
            $constants .= '    public const ' . $constName . ' = ' . var_export($node['nodeId'], true) . ";\n\n";
        }

        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace {$namespace};

        /**
         * NodeId constants generated from a NodeSet2.xml file.
         *
         * @generated
         */
        class {$className}
        {
        {$constants}}
        PHP;
    }

    /**
     * Generate a readonly DTO class for a structured DataType.
     *
     * @param string $className The DTO class name.
     * @param array<array{name: string, dataType: string, valueRank?: int, isOptional?: bool, codec?: array{kind: string, type: int|string}}> $fields The structure fields, resolved by {@see DataTypeResolver} when they carry a `codec`.
     * @param string $namespace The PHP namespace.
     * @param array<string, string> $enumFieldMap DataType NodeId → enum class name (short), for fields without a `codec`.
     * @param bool $isUnion Whether at most one field is set.
     * @return string The generated PHP code.
     */
    public function generateDtoClass(string $className, array $fields, string $namespace, array $enumFieldMap = [], bool $isUnion = false): string
    {
        $properties = '';
        $imports = [];
        $reserved = [strtolower($className)];
        foreach ($fields as $field) {
            $codec = $this->codecOf($field, $enumFieldMap);
            if ($codec['kind'] === 'structure') {
                $reserved[] = strtolower($codec['type']);
            }
        }

        foreach ($fields as $field) {
            $codec = $this->codecOf($field, $enumFieldMap);
            $isNullable = $isUnion || ($field['isOptional'] ?? false);

            if (($field['valueRank'] ?? -1) >= 0) {
                $phpType = $isNullable ? '?array' : 'array';
            } elseif ($codec['kind'] === 'enum') {
                $phpType = "Enums\\{$codec['type']}|int" . ($isNullable ? '|null' : '');
                $imports["{$namespace}\\Enums"] = true;
            } elseif ($codec['kind'] === 'unknown') {
                $phpType = 'mixed';
            } else {
                $phpType = $codec['kind'] === 'structure' ? $codec['type'] : self::BUILTIN_TYPES[$codec['type']][1];
                if ($codec['kind'] === 'builtin' && ctype_upper($phpType[0])) {
                    $import = "PhpOpcua\\Client\\Types\\{$phpType}";
                    if (in_array(strtolower($phpType), $reserved, true)) {
                        $phpType = '\\' . $import;
                    } else {
                        $imports[$import] = true;
                    }
                }
                if ($isNullable && $phpType[0] !== '?') {
                    $phpType = '?' . $phpType;
                }
            }

            $default = $isUnion ? ' = null' : '';
            $properties .= "        public {$phpType} \${$field['name']}{$default},\n";
        }
        if ($isUnion) {
            $properties .= "        public ?int \$SwitchField = null,\n";
        }

        ksort($imports);
        $useBlock = $imports === [] ? '' : "\n" . implode('', array_map(static fn (string $class): string => "use {$class};\n", array_keys($imports)));
        $unionDoc = $isUnion ? "\n *\n * Union: at most one field is set. SwitchField is its position, starting at 1, or 0 for none;\n * leave it null to have it worked out from the field that is set." : '';

        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace {$namespace}\\Types;
        {$useBlock}
        /**
         * DTO for the {$className} structured data type.{$unionDoc}
         *
         * @generated
         */
        readonly class {$className}
        {
            public function __construct(
        {$properties}    ) {
            }
        }
        PHP;
    }

    /**
     * Generate a Codec class for a structured DataType that returns a DTO.
     *
     * @param string $codecName The codec class name.
     * @param string $dtoName The DTO class name.
     * @param array<array{name: string, dataType: string, valueRank?: int, isOptional?: bool, codec?: array{kind: string, type: int|string}}> $fields The structure fields, resolved by {@see DataTypeResolver} when they carry a `codec`.
     * @param string $namespace The PHP namespace.
     * @param array<string, string> $enumFieldMap DataType NodeId → enum class name (short), for fields without a `codec`.
     * @param bool $isUnion Whether at most one field is encoded, after its position.
     * @param bool $isRecursive Whether the structure can contain itself; its codec then limits the nesting.
     * @return string The generated PHP code.
     */
    public function generateCodecClass(string $codecName, string $dtoName, array $fields, string $namespace, array $enumFieldMap = [], bool $isUnion = false, bool $isRecursive = false): string
    {
        $parts = [];
        $usesArrays = false;
        $usesEnums = false;
        $usesDiagnostics = false;
        foreach ($fields as $field) {
            $codec = $this->codecOf($field, $enumFieldMap);
            $usesEnums = $usesEnums || $codec['kind'] === 'enum';
            $usesDiagnostics = $usesDiagnostics || $codec === ['kind' => 'builtin', 'type' => self::DIAGNOSTIC_INFO];
            $value = "\$value->{$field['name']}";

            if (($field['valueRank'] ?? -1) >= 0) {
                $usesArrays = true;
                $read = "\$this->readArray(\$decoder, fn () => {$this->readExpression($codec)})";
                $write = "\$this->writeArray(\$encoder, {$value}, fn (\$item) => {$this->writeExpression($codec, '$item')})";
            } else {
                $read = $this->readExpression($codec);
                $write = $this->writeExpression($codec, $value);
            }

            $parts[] = ['name' => $field['name'], 'optional' => $field['isOptional'] ?? false, 'read' => $read, 'write' => $write];
        }

        $hasOptional = in_array(true, array_column($parts, 'optional'), true);
        [$decodeBody, $encodeBody] = match (true) {
            $isUnion => $this->unionBodies($dtoName, $parts),
            $hasOptional => $this->optionalFieldsBodies($dtoName, $parts),
            default => $this->plainBodies($dtoName, $parts),
        };

        $helpers = ($usesArrays ? self::ARRAY_HELPERS : '') . ($usesDiagnostics ? self::DIAGNOSTIC_INFO_HELPER : '');

        // Codecs live in {$namespace}\Codecs, so a relative `Enums\Foo` reference
        // would resolve to {$namespace}\Codecs\Enums\Foo. Import the namespace.
        $enumImport = $usesEnums ? "use {$namespace}\\Enums;\n" : '';
        $exceptionImport = $isUnion || $hasOptional || $usesDiagnostics || $usesArrays || $isRecursive ? "use PhpOpcua\\Client\\Exception\\EncodingException;\n" : '';

        $depthProperty = '';
        $nestedMethod = '';
        if ($isRecursive) {
            $depthProperty = "    private const MAX_NESTING_DEPTH = 64;\n\n    private static int \$depth = 0;\n\n";
            $nestedMethod = "\n    private function decodeFields(BinaryDecoder \$decoder): {$dtoName}\n    {\n{$decodeBody}    }\n";
            $decodeBody = self::NESTING_GUARD;
        }

        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace {$namespace}\\Codecs;

        use PhpOpcua\\Client\\Encoding\\BinaryDecoder;
        use PhpOpcua\\Client\\Encoding\\BinaryEncoder;
        use PhpOpcua\\Client\\Encoding\\ExtensionObjectCodec;
        {$exceptionImport}{$enumImport}use {$namespace}\\Types\\{$dtoName};

        /**
         * Codec for the {$dtoName} structured data type.
         *
         * @generated
         */
        class {$codecName} implements ExtensionObjectCodec
        {
        {$depthProperty}    /**
             * @param BinaryDecoder \$decoder
             * @return {$dtoName}
             */
            public function decode(BinaryDecoder \$decoder): {$dtoName}
            {
        {$decodeBody}    }

            /**
             * @param BinaryEncoder \$encoder
             * @param mixed \$value
             * @return void
             */
            public function encode(BinaryEncoder \$encoder, mixed \$value): void
            {
        {$encodeBody}    }
        {$nestedMethod}{$helpers}}
        PHP;
    }

    /**
     * @param string $dtoName
     * @param list<array{name: string, optional: bool, read: string, write: string}> $parts
     * @return array{string, string}
     */
    private function plainBodies(string $dtoName, array $parts): array
    {
        $decode = "        return new {$dtoName}(\n";
        $encode = '';
        foreach ($parts as $part) {
            $decode .= "            {$part['read']},\n";
            $encode .= "        {$part['write']};\n";
        }

        return [$decode . "        );\n", $encode];
    }

    /**
     * An UInt32 mask comes first, with one bit for each optional field, in order.
     *
     * @param string $dtoName
     * @param list<array{name: string, optional: bool, read: string, write: string}> $parts
     * @return array{string, string}
     */
    private function optionalFieldsBodies(string $dtoName, array $parts): array
    {
        $arguments = '';
        $mask = '';
        $writes = '';
        $bit = 0;
        foreach ($parts as $part) {
            if (! $part['optional']) {
                $arguments .= "            {$part['read']},\n";
                $writes .= "        {$part['write']};\n";

                continue;
            }

            $flag = sprintf('0x%X', 1 << $bit++);
            $arguments .= "            (\$mask & {$flag}) !== 0 ? {$part['read']} : null,\n";
            $mask .= "        \$mask |= \$value->{$part['name']} !== null ? {$flag} : 0;\n";
            $writes .= "        if (\$value->{$part['name']} !== null) {\n            {$part['write']};\n        }\n";
        }

        $known = sprintf('0x%X', (1 << $bit) - 1);
        $decode = "        \$mask = \$decoder->readUInt32();\n"
            . "        if ((\$mask & ~{$known}) !== 0) {\n"
            . "            throw new EncodingException(sprintf('{$dtoName}: unknown optional fields in the encoding mask 0x%X.', \$mask));\n"
            . "        }\n\n"
            . "        return new {$dtoName}(\n{$arguments}        );\n";

        return [$decode, "        \$mask = 0;\n{$mask}        \$encoder->writeUInt32(\$mask);\n{$writes}"];
    }

    /**
     * An UInt32 comes first, with the position of the only encoded field.
     *
     * @param string $dtoName
     * @param list<array{name: string, optional: bool, read: string, write: string}> $parts
     * @return array{string, string}
     */
    private function unionBodies(string $dtoName, array $parts): array
    {
        $reads = '';
        $set = '';
        $writes = '';
        foreach ($parts as $index => $part) {
            $position = $index + 1;
            $reads .= "            {$position} => new {$dtoName}({$part['name']}: {$part['read']}, SwitchField: {$position}),\n";
            $set .= "            \$value->{$part['name']} !== null => {$position},\n";
            $writes .= "            {$position} => {$part['write']},\n";
        }

        $unknown = "            default => throw new EncodingException(\"{$dtoName}: unknown union field {\$switchField}.\"),\n";
        $decode = "        \$switchField = \$decoder->readUInt32();\n\n"
            . "        return match (\$switchField) {\n            0 => new {$dtoName}(SwitchField: 0),\n{$reads}{$unknown}        };\n";
        $encode = "        \$switchField = \$value->SwitchField ?? match (true) {\n{$set}            default => 0,\n        };\n"
            . "        \$encoder->writeUInt32(\$switchField);\n"
            . "        match (\$switchField) {\n            0 => null,\n{$writes}{$unknown}        };\n";

        return [$decode, $encode];
    }

    /**
     * @param array{kind: string, type: int|string} $codec
     * @return string
     */
    private function readExpression(array $codec): string
    {
        return match ($codec['kind']) {
            'enum' => "Enums\\{$codec['type']}::tryFrom(\$raw = \$decoder->readInt32()) ?? \$raw",
            'structure' => "(new {$codec['type']}Codec())->decode(\$decoder)",
            'unknown' => '$decoder->readExtensionObject()',
            default => '$decoder->read' . self::BUILTIN_TYPES[$codec['type']][0] . '()',
        };
    }

    /**
     * @param array{kind: string, type: int|string} $codec
     * @param string $value
     * @return string
     */
    private function writeExpression(array $codec, string $value): string
    {
        return match (true) {
            $codec['kind'] === 'enum' => "\$encoder->writeInt32({$value} instanceof Enums\\{$codec['type']} ? {$value}->value : {$value})",
            $codec['kind'] === 'structure' => "(new {$codec['type']}Codec())->encode(\$encoder, {$value})",
            $codec['kind'] === 'unknown' => "\$encoder->writeExtensionObject({$value})",
            $codec['type'] === self::DIAGNOSTIC_INFO => "\$this->writeDiagnosticInfo(\$encoder, {$value})",
            default => '$encoder->write' . self::BUILTIN_TYPES[$codec['type']][0] . "({$value})",
        };
    }

    /**
     * @param array{dataType: string, codec?: array{kind: string, type: int|string}} $field
     * @param array<string, string> $enumFieldMap
     * @return array{kind: string, type: int|string}
     */
    private function codecOf(array $field, array $enumFieldMap): array
    {
        if (isset($field['codec'])) {
            return $field['codec'];
        }

        if (isset($enumFieldMap[$field['dataType']])) {
            return ['kind' => 'enum', 'type' => $enumFieldMap[$field['dataType']]];
        }

        $builtin = str_starts_with($field['dataType'], 'i=') ? (int) substr($field['dataType'], 2) : 0;

        return isset(self::BUILTIN_TYPES[$builtin])
            ? ['kind' => 'builtin', 'type' => $builtin]
            : ['kind' => 'unknown', 'type' => $field['dataType']];
    }

    /**
     * Generate a Registrar class that implements GeneratedTypeRegistrar.
     *
     * @param string $className The registrar class name.
     * @param array<array{encodingId: string, codecClass: string, constName: ?string}> $codecs Codec registrations.
     * @param array<string, array{enumClass: string, constName: ?string}> $enumMappings NodeId → enum info.
     * @param string $nodeIdClassName The NodeIds class name for constant references.
     * @param string $namespace The PHP namespace.
     * @param array<string> $dependencyClasses Fully qualified class names of dependency registrars.
     * @param array<int, string> $namespaceUris Namespace URIs of the source file, by index.
     * @return string The generated PHP code.
     */
    public function generateRegistrarClass(string $className, array $codecs, array $enumMappings, string $nodeIdClassName, string $namespace, array $dependencyClasses = [], array $namespaceUris = []): string
    {
        $codecRegistrations = '';
        foreach ($codecs as $codec) {
            $nodeIdRef = $codec['constName'] !== null
                ? "{$nodeIdClassName}::{$codec['constName']}"
                : var_export($codec['encodingId'], true);
            $codecRegistrations .= "        \$this->register(\$repository, {$nodeIdRef}, new Codecs\\{$codec['codecClass']}());\n";
        }

        $enumEntries = '';
        foreach ($enumMappings as $nodeId => $info) {
            $nodeIdRef = $info['constName'] !== null
                ? "{$nodeIdClassName}::{$info['constName']}"
                : var_export($nodeId, true);
            $enumEntries .= "            {$nodeIdRef} => Enums\\{$info['enumClass']}::class,\n";
        }

        $depEntries = '';
        foreach ($dependencyClasses as $depClass) {
            $depEntries .= "            new \\{$depClass}(false, \$this->namespaceArray),\n";
        }

        $uriEntries = '';
        foreach ($namespaceUris as $index => $uri) {
            $uriEntries .= "        {$index} => " . var_export($uri, true) . ",\n";
        }

        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace {$namespace};

        use PhpOpcua\\Client\\Encoding\\ExtensionObjectCodec;
        use PhpOpcua\\Client\\Repository\\ExtensionObjectRepository;
        use PhpOpcua\\Client\\Repository\\GeneratedTypeRegistrar;
        use PhpOpcua\\Client\\Types\\NodeId;

        /**
         * Registers all generated codecs and enum mappings.
         *
         * @generated
         */
        class {$className} implements GeneratedTypeRegistrar
        {
            /** Namespaces of the source file, by the index its NodeIds use. */
            public const NAMESPACE_URIS = [
        {$uriEntries}    ];

            /**
             * @param bool \$only If true, skip loading dependency registrars.
             * @param string[] \$namespaceArray NamespaceArray of the server (i=2255). The indexes of the source file are used when it is empty.
             */
            public function __construct(public bool \$only = false, private readonly array \$namespaceArray = [])
            {
            }

            /**
             * @param ExtensionObjectRepository \$repository
             * @return void
             */
            public function registerCodecs(ExtensionObjectRepository \$repository): void
            {
        {$codecRegistrations}    }

            /**
             * @return array<string, class-string<\\BackedEnum>>
             */
            public function getEnumMappings(): array
            {
                \$mappings = [];
                foreach ([
        {$enumEntries}        ] as \$nodeId => \$enumClass) {
                    \$serverNodeId = \$this->serverNodeId(\$nodeId);
                    if (\$serverNodeId !== null) {
                        \$mappings[\$serverNodeId] = \$enumClass;
                    }
                }

                return \$mappings;
            }

            /**
             * @return GeneratedTypeRegistrar[]
             */
            public function dependencyRegistrars(): array
            {
                return [
        {$depEntries}        ];
            }

            private function register(ExtensionObjectRepository \$repository, string \$encodingId, ExtensionObjectCodec \$codec): void
            {
                \$serverNodeId = \$this->serverNodeId(\$encodingId);
                if (\$serverNodeId !== null) {
                    \$repository->register(NodeId::parse(\$serverNodeId), \$codec);
                }
            }

            /**
             * Replace the namespace index of the source file with the one the server uses.
             *
             * @param string \$nodeId
             * @return ?string Null when the server does not have the namespace.
             */
            private function serverNodeId(string \$nodeId): ?string
            {
                if (\$this->namespaceArray === [] || preg_match('/^ns=(\\d+);(.+)\$/s', \$nodeId, \$match) !== 1) {
                    return \$nodeId;
                }

                \$index = array_search(self::NAMESPACE_URIS[(int) \$match[1]] ?? null, \$this->namespaceArray, true);

                return \$index === false ? null : "ns={\$index};{\$match[2]}";
            }
        }
        PHP;
    }

    /**
     * Generate a PHP enum class from an OPC UA enumeration definition.
     *
     * @param string $enumName The enum name.
     * @param array<array{name: string, value: int}> $values The enum values.
     * @param string $namespace The PHP namespace.
     * @return string The generated PHP code.
     */
    public function generateEnumClass(string $enumName, array $values, string $namespace): string
    {
        $cases = '';
        $usedNames = [];
        foreach ($values as $v) {
            $name = PhpName::forConstant($v['name']);
            $caseName = $name;
            for ($i = 2; isset($usedNames[$caseName]); $i++) {
                $caseName = "{$name}_{$i}";
            }
            $usedNames[$caseName] = true;
            $cases .= "    case {$caseName} = {$v['value']};\n";
        }

        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace {$namespace}\\Enums;

        /**
         * OPC UA enumeration type: {$enumName}.
         *
         * @generated
         */
        enum {$enumName}: int
        {
        {$cases}}
        PHP;
    }
}
