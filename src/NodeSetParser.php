<?php

declare(strict_types=1);

namespace PhpOpcua\Cli;

use SimpleXMLElement;

/**
 * Parses OPC UA NodeSet2.xml files and extracts nodes, structured DataTypes, and encoding references.
 */
class NodeSetParser
{
    private const NS = 'http://opcfoundation.org/UA/2011/03/UANodeSet.xsd';

    public const STANDARD_URI = 'http://opcfoundation.org/UA/';

    private const BUILTIN_TYPE_IDS = [
        'Boolean' => 1, 'SByte' => 2, 'Byte' => 3,
        'Int16' => 4, 'UInt16' => 5, 'Int32' => 6, 'UInt32' => 7,
        'Int64' => 8, 'UInt64' => 9, 'Float' => 10, 'Double' => 11,
        'String' => 12, 'DateTime' => 13, 'Guid' => 14, 'ByteString' => 15,
        'NodeId' => 17, 'QualifiedName' => 20, 'LocalizedText' => 21,
    ];

    /** @var array<string, string> */
    private array $aliases = [];

    /** @var array<string, array{nodeId: string, browseName: string, displayName: string, type: string}> */
    private array $nodes = [];

    /** @var array<string, array{nodeId: string, name: string, encodingId: ?string, fields: array<array{name: string, dataType: string}>}> */
    private array $dataTypes = [];

    /** @var array<string, array{nodeId: string, name: string, values: array<array{name: string, value: int}>}> */
    private array $enumerations = [];

    /** @var array<array{modelUri: string, version: ?string}> */
    private array $requiredModels = [];

    /** @var array<int, string> */
    private array $namespaceUris = [self::STANDARD_URI];

    /** @var array<string, string> Browse names of the encoding objects, by NodeId. */
    private array $encodingNames = [];

    /** @var array<string, string> Binary encoding NodeIds declared by the encoding object itself, by DataType NodeId. */
    private array $binaryEncodings = [];

    /** @var array<string, array{name: string, base: ?string, abstract: bool, union: bool, optionSet: bool, defined: bool, encodingId: ?string, fields: array<array{name: string, dataType: string, valueRank: int, isOptional: bool, allowSubTypes: bool}>}> */
    private array $typeDefinitions = [];

    /**
     * Parse a NodeSet2.xml file.
     *
     * @param string $filePath Absolute path to the XML file.
     * @return self
     */
    public function parse(string $filePath): self
    {
        $xml = simplexml_load_file($filePath, SimpleXMLElement::class, LIBXML_NONET);
        if ($xml === false) {
            throw new \RuntimeException("Failed to parse XML file: {$filePath}");
        }

        $xml->registerXPathNamespace('nodeset', self::NS);

        $this->parseAliases($xml);
        $this->parseNamespaces($xml);
        $this->parseEncodings($xml);
        $this->parseNodes($xml);
        $this->parseDataTypes($xml);
        $this->parseRequiredModels($xml);

        return $this;
    }

    /**
     * @return array<string, array{nodeId: string, browseName: string, displayName: string, type: string}>
     */
    public function getNodes(): array
    {
        return $this->nodes;
    }

    /**
     * @return array<string, array{nodeId: string, name: string, encodingId: ?string, fields: array<array{name: string, dataType: string}>}>
     */
    public function getDataTypes(): array
    {
        return $this->dataTypes;
    }

    /**
     * @return array<string, array{nodeId: string, name: string, values: array<array{name: string, value: int}>}>
     */
    public function getEnumerations(): array
    {
        return $this->enumerations;
    }

    /**
     * @return array<array{modelUri: string, version: ?string}>
     */
    public function getRequiredModels(): array
    {
        return $this->requiredModels;
    }

    /**
     * Namespace URIs of the file, by the index its NodeIds use.
     *
     * @return array<int, string>
     */
    public function getNamespaceUris(): array
    {
        return $this->namespaceUris;
    }

    /**
     * Every DataType of the file, keyed as {@see self::absoluteId()} does. Bases and field types use the same keys.
     *
     * @return array<string, array{name: string, base: ?string, abstract: bool, union: bool, optionSet: bool, defined: bool, encodingId: ?string, fields: array<array{name: string, dataType: string, valueRank: int, isOptional: bool, allowSubTypes: bool}>}>
     */
    public function getTypeDefinitions(): array
    {
        return $this->typeDefinitions;
    }

    /**
     * Replace the namespace index of a NodeId with its URI, so that it can be compared across files.
     *
     * @param string $nodeId
     * @return string `<uri>|<identifier>`, for example `http://opcfoundation.org/UA/|i=12`.
     */
    public function absoluteId(string $nodeId): string
    {
        if (preg_match('/^ns=(\d+);(.+)$/s', $nodeId, $match) !== 1) {
            return self::STANDARD_URI . '|' . $nodeId;
        }

        return ($this->namespaceUris[(int) $match[1]] ?? "ns={$match[1]}") . '|' . $match[2];
    }

    /**
     * @return array<string, string>
     */
    public function getAliases(): array
    {
        return $this->aliases;
    }

    /**
     * @param SimpleXMLElement $xml
     * @return void
     */
    private function parseAliases(SimpleXMLElement $xml): void
    {
        foreach ($xml->xpath('//nodeset:Aliases/nodeset:Alias') ?: [] as $alias) {
            $name = (string) $alias['Alias'];
            $nodeId = (string) $alias;
            $this->aliases[$name] = $nodeId;
        }
    }

    private function parseNamespaces(SimpleXMLElement $xml): void
    {
        foreach ($xml->xpath('//nodeset:NamespaceUris/nodeset:Uri') ?: [] as $uri) {
            $this->namespaceUris[] = trim((string) $uri);
        }
    }

    private function parseEncodings(SimpleXMLElement $xml): void
    {
        foreach ($xml->xpath('//nodeset:UAObject') ?: [] as $object) {
            $browseName = $this->cleanBrowseName((string) $object['BrowseName']);
            if (! in_array($browseName, ['Default Binary', 'Default XML', 'Default JSON'], true)) {
                continue;
            }

            $nodeId = (string) $object['NodeId'];
            $this->encodingNames[$nodeId] = $browseName;
            if ($browseName !== 'Default Binary') {
                continue;
            }

            foreach ($object->References->Reference ?? [] as $ref) {
                if ($this->isReference($ref, 'HasEncoding', 'i=38') && (string) $ref['IsForward'] === 'false') {
                    $this->binaryEncodings[$this->resolveDataType(trim((string) $ref))] = $nodeId;
                }
            }
        }
    }

    private function isReference(SimpleXMLElement $ref, string $name, string $nodeId): bool
    {
        $type = (string) $ref['ReferenceType'];

        return $type === $name || ($this->aliases[$type] ?? $type) === $nodeId;
    }

    /**
     * @param SimpleXMLElement $xml
     * @return void
     */
    private function parseNodes(SimpleXMLElement $xml): void
    {
        $nodeTypes = ['UAObject', 'UAVariable', 'UAMethod', 'UAObjectType', 'UAVariableType', 'UAReferenceType'];

        foreach ($nodeTypes as $nodeType) {
            foreach ($xml->xpath("//nodeset:{$nodeType}") ?: [] as $node) {
                $nodeId = (string) $node['NodeId'];
                $browseName = (string) $node['BrowseName'];
                $displayName = isset($node->DisplayName) ? (string) $node->DisplayName : $browseName;

                $cleanName = $this->cleanBrowseName($browseName);
                if ($cleanName === 'Default Binary') {
                    continue;
                }

                $this->nodes[$nodeId] = [
                    'nodeId' => $nodeId,
                    'browseName' => $cleanName,
                    'displayName' => $displayName,
                    'type' => $nodeType,
                ];
            }
        }
    }

    /**
     * @param SimpleXMLElement $xml
     * @return void
     */
    private function parseDataTypes(SimpleXMLElement $xml): void
    {
        foreach ($xml->xpath('//nodeset:UADataType') ?: [] as $dt) {
            $nodeId = (string) $dt['NodeId'];
            $browseName = $this->cleanBrowseName((string) $dt['BrowseName']);
            $displayName = isset($dt->DisplayName) ? (string) $dt->DisplayName : $browseName;

            $definition = isset($dt->Definition) ? $dt->Definition : null;
            $this->typeDefinitions[$this->absoluteId($nodeId)] = $this->describeType($dt, $definition, $displayName);
            if ($definition === null) {
                $this->nodes[$nodeId] = [
                    'nodeId' => $nodeId,
                    'browseName' => $browseName,
                    'displayName' => $displayName,
                    'type' => 'UADataType',
                ];

                continue;
            }

            if ($this->isEnumeration($definition)) {
                $this->enumerations[$nodeId] = [
                    'nodeId' => $nodeId,
                    'name' => $this->cleanBrowseName((string) ($definition['Name'] ?? $displayName)),
                    'values' => $this->parseEnumValues($definition),
                ];
            } else {
                $encodingId = $this->findEncodingId($dt);
                $fields = $this->parseFields($definition);

                $this->dataTypes[$nodeId] = [
                    'nodeId' => $nodeId,
                    'name' => $displayName,
                    'encodingId' => $encodingId,
                    'fields' => $fields,
                ];
            }

            $this->nodes[$nodeId] = [
                'nodeId' => $nodeId,
                'browseName' => $browseName,
                'displayName' => $displayName,
                'type' => 'UADataType',
            ];
        }
    }

    /**
     * @param SimpleXMLElement $dt
     * @param ?SimpleXMLElement $definition
     * @param string $displayName
     * @return array{name: string, base: ?string, abstract: bool, union: bool, optionSet: bool, defined: bool, encodingId: ?string, fields: array<array{name: string, dataType: string, valueRank: int, isOptional: bool, allowSubTypes: bool}>}
     */
    private function describeType(SimpleXMLElement $dt, ?SimpleXMLElement $definition, string $displayName): array
    {
        $base = null;
        foreach ($dt->References->Reference ?? [] as $ref) {
            if ($this->isReference($ref, 'HasSubtype', 'i=45') && (string) $ref['IsForward'] === 'false') {
                $base = $this->absoluteId($this->resolveDataType(trim((string) $ref)));
            }
        }

        $hasValues = $definition !== null && $this->isEnumeration($definition);
        if ($base === null && $definition !== null) {
            $base = self::STANDARD_URI . '|' . ($hasValues ? 'i=29' : 'i=22');
        }

        $name = $hasValues ? $this->cleanBrowseName((string) ($definition['Name'] ?? $displayName)) : $displayName;
        $fields = [];
        foreach ($definition !== null && ! $hasValues ? $this->parseFields($definition) : [] as $field) {
            $field['dataType'] = $this->absoluteId($field['dataType']);
            $fields[] = $field;
        }

        return [
            'name' => $name,
            'base' => $base,
            'abstract' => (string) $dt['IsAbstract'] === 'true',
            'union' => $definition !== null && (string) $definition['IsUnion'] === 'true',
            'optionSet' => $hasValues && (string) $definition['IsOptionSet'] === 'true',
            'defined' => $definition !== null,
            'encodingId' => $this->findEncodingId($dt),
            'fields' => $fields,
        ];
    }

    /**
     * @param SimpleXMLElement $definition
     * @return array<array{name: string, dataType: string, valueRank: int, isOptional: bool, allowSubTypes: bool}>
     */
    private function parseFields(SimpleXMLElement $definition): array
    {
        $fields = [];
        foreach ($definition->Field ?? [] as $field) {
            $dataTypeRef = (string) $field['DataType'];
            $resolvedType = $dataTypeRef === '' ? 'i=24' : $this->resolveDataType($dataTypeRef);

            $fields[] = [
                'name' => PhpName::forProperty((string) $field['Name']),
                'dataType' => $resolvedType,
                'valueRank' => (int) ($field['ValueRank'] ?? -1),
                'isOptional' => ((string) ($field['IsOptional'] ?? 'false')) === 'true',
                'allowSubTypes' => ((string) ($field['AllowSubTypes'] ?? 'false')) === 'true',
            ];
        }

        return $fields;
    }

    /**
     * NodeId of the binary encoding, which is the type a server sends with the encoded value.
     *
     * @param SimpleXMLElement $dt
     * @return ?string
     */
    private function findEncodingId(SimpleXMLElement $dt): ?string
    {
        $undeclared = null;
        foreach ($dt->References->Reference ?? [] as $ref) {
            if (! $this->isReference($ref, 'HasEncoding', 'i=38') || (string) $ref['IsForward'] === 'false') {
                continue;
            }

            $encodingId = trim((string) $ref);
            $name = $this->encodingNames[$encodingId] ?? null;
            if ($name === 'Default Binary') {
                return $encodingId;
            }
            if ($name === null) {
                $undeclared ??= $encodingId;
            }
        }

        return $this->binaryEncodings[(string) $dt['NodeId']] ?? $undeclared;
    }

    /**
     * @param string $dataTypeRef
     * @return string
     */
    private function resolveDataType(string $dataTypeRef): string
    {
        if (isset($this->aliases[$dataTypeRef])) {
            return $this->aliases[$dataTypeRef];
        }

        if (isset(self::BUILTIN_TYPE_IDS[$dataTypeRef])) {
            return 'i=' . self::BUILTIN_TYPE_IDS[$dataTypeRef];
        }

        return $dataTypeRef;
    }

    /**
     * @param string $browseName
     * @return string
     */
    private function cleanBrowseName(string $browseName): string
    {
        if (str_contains($browseName, ':')) {
            return substr($browseName, strpos($browseName, ':') + 1);
        }

        return $browseName;
    }

    /**
     * @param SimpleXMLElement $xml
     * @return void
     */
    private function parseRequiredModels(SimpleXMLElement $xml): void
    {
        foreach ($xml->xpath('//nodeset:Models/nodeset:Model/nodeset:RequiredModel') ?: [] as $req) {
            $this->requiredModels[] = [
                'modelUri' => (string) $req['ModelUri'],
                'version' => ((string) ($req['Version'] ?? '')) ?: null,
            ];
        }
    }

    /**
     * @param SimpleXMLElement $definition
     * @return bool
     */
    private function isEnumeration(SimpleXMLElement $definition): bool
    {
        foreach ($definition->Field ?? [] as $field) {
            if (isset($field['Value'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param SimpleXMLElement $definition
     * @return array<array{name: string, value: int}>
     */
    private function parseEnumValues(SimpleXMLElement $definition): array
    {
        $values = [];
        foreach ($definition->Field ?? [] as $field) {
            $values[] = [
                'name' => (string) $field['Name'],
                'value' => (int) ($field['Value'] ?? 0),
            ];
        }

        return $values;
    }
}
