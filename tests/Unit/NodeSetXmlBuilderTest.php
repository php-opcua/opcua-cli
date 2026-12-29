<?php

declare(strict_types=1);

use PhpOpcua\Cli\NodeSetXmlBuilder;
use PhpOpcua\Client\Types\NodeClass;

describe('NodeSetXmlBuilder', function () {

    it('builds valid XML with namespace URIs', function () {
        $builder = new NodeSetXmlBuilder();
        $xml = $builder->build([], ['http://example.com/test/']);

        expect($xml)->toContain('<?xml');
        expect($xml)->toContain('UANodeSet');
        expect($xml)->toContain('http://example.com/test/');
        expect($xml)->toContain('<Aliases>');
    });

    it('builds UAObject node', function () {
        $builder = new NodeSetXmlBuilder();
        $nodes = [
            [
                'nodeId' => 'ns=1;i=1000',
                'nodeClass' => NodeClass::Object->value,
                'browseName' => '1:TestFolder',
                'displayName' => 'TestFolder',
                'references' => [],
                'attributes' => [],
            ],
        ];

        $xml = $builder->build($nodes, ['http://example.com/']);

        expect($xml)->toContain('<UAObject');
        expect($xml)->toContain('NodeId="ns=1;i=1000"');
        expect($xml)->toContain('BrowseName="1:TestFolder"');
        expect($xml)->toContain('<DisplayName>TestFolder</DisplayName>');
    });

    it('builds UAVariable with DataType and ValueRank', function () {
        $builder = new NodeSetXmlBuilder();
        $nodes = [
            [
                'nodeId' => 'ns=1;i=2001',
                'nodeClass' => NodeClass::Variable->value,
                'browseName' => '1:Temperature',
                'displayName' => 'Temperature',
                'references' => [],
                'attributes' => ['DataType' => 'i=11', 'ValueRank' => 1],
            ],
        ];

        $xml = $builder->build($nodes, []);

        expect($xml)->toContain('<UAVariable');
        expect($xml)->toContain('DataType="i=11"');
        expect($xml)->toContain('ValueRank="1"');
    });

    it('builds UADataType with Definition', function () {
        $builder = new NodeSetXmlBuilder();
        $nodes = [
            [
                'nodeId' => 'ns=1;i=3001',
                'nodeClass' => NodeClass::DataType->value,
                'browseName' => '1:TestPoint',
                'displayName' => 'TestPoint',
                'references' => [],
                'attributes' => [
                    'definition' => [
                        'fields' => [
                            ['name' => 'X', 'dataType' => 'i=11', 'valueRank' => -1, 'isOptional' => false],
                            ['name' => 'Y', 'dataType' => 'i=11', 'valueRank' => -1, 'isOptional' => false],
                        ],
                    ],
                ],
            ],
        ];

        $xml = $builder->build($nodes, []);

        expect($xml)->toContain('<UADataType');
        expect($xml)->toContain('<Definition Name="TestPoint"');
        expect($xml)->toContain('Name="X"');
        expect($xml)->toContain('DataType="i=11"');
    });

    it('builds references for nodes', function () {
        $builder = new NodeSetXmlBuilder();
        $nodes = [
            [
                'nodeId' => 'ns=1;i=1000',
                'nodeClass' => NodeClass::Object->value,
                'browseName' => '1:Folder',
                'displayName' => 'Folder',
                'references' => [
                    ['referenceType' => 'i=47', 'isForward' => true, 'targetId' => 'ns=1;i=2001'],
                    ['referenceType' => 'i=35', 'isForward' => false, 'targetId' => 'i=85'],
                ],
                'attributes' => [],
            ],
        ];

        $xml = $builder->build($nodes, []);

        expect($xml)->toContain('<References>');
        expect($xml)->toContain('ReferenceType="i=47"');
        expect($xml)->toContain('ns=1;i=2001');
        expect($xml)->toContain('IsForward="false"');
    });

    it('builds UAObjectType with IsAbstract', function () {
        $builder = new NodeSetXmlBuilder();
        $nodes = [
            [
                'nodeId' => 'ns=1;i=4001',
                'nodeClass' => NodeClass::ObjectType->value,
                'browseName' => '1:DeviceType',
                'displayName' => 'DeviceType',
                'references' => [],
                'attributes' => ['IsAbstract' => true],
            ],
        ];

        $xml = $builder->build($nodes, []);

        expect($xml)->toContain('<UAObjectType');
        expect($xml)->toContain('IsAbstract="true"');
    });

    it('builds enum Definition with Value attributes', function () {
        $builder = new NodeSetXmlBuilder();
        $nodes = [
            [
                'nodeId' => 'ns=1;i=3010',
                'nodeClass' => NodeClass::DataType->value,
                'browseName' => '1:StatusEnum',
                'displayName' => 'StatusEnum',
                'references' => [],
                'attributes' => [
                    'definition' => [
                        'fields' => [
                            ['name' => 'Off', 'value' => 0],
                            ['name' => 'Running', 'value' => 1],
                        ],
                    ],
                ],
            ],
        ];

        $xml = $builder->build($nodes, []);

        expect($xml)->toContain('Name="Off"');
        expect($xml)->toContain('Value="0"');
        expect($xml)->toContain('Name="Running"');
        expect($xml)->toContain('Value="1"');
    });

    it('skips unknown nodeClass', function () {
        $builder = new NodeSetXmlBuilder();
        $nodes = [
            [
                'nodeId' => 'ns=1;i=9999',
                'nodeClass' => 999, // Unknown
                'browseName' => '1:Unknown',
                'displayName' => 'Unknown',
                'references' => [],
                'attributes' => [],
            ],
        ];

        $xml = $builder->build($nodes, []);

        expect($xml)->not->toContain('ns=1;i=9999');
    });

    it('builds UAReferenceType with Symmetric', function () {
        $builder = new NodeSetXmlBuilder();
        $nodes = [
            [
                'nodeId' => 'ns=1;i=6001',
                'nodeClass' => NodeClass::ReferenceType->value,
                'browseName' => '1:PeerOf',
                'displayName' => 'PeerOf',
                'references' => [],
                'attributes' => ['Symmetric' => true],
            ],
        ];

        $xml = $builder->build($nodes, []);

        expect($xml)->toContain('<UAReferenceType');
        expect($xml)->toContain('Symmetric="true"');
    });

    it('builds Definition with ValueRank and IsOptional fields', function () {
        $builder = new NodeSetXmlBuilder();
        $nodes = [
            [
                'nodeId' => 'ns=1;i=3050',
                'nodeClass' => NodeClass::DataType->value,
                'browseName' => '1:ComplexType',
                'displayName' => 'ComplexType',
                'references' => [],
                'attributes' => [
                    'definition' => [
                        'fields' => [
                            ['name' => 'Items', 'dataType' => 'i=6', 'valueRank' => 1, 'isOptional' => false],
                            ['name' => 'Extra', 'dataType' => 'i=12', 'valueRank' => -1, 'isOptional' => true],
                        ],
                    ],
                ],
            ],
        ];

        $xml = $builder->build($nodes, []);

        expect($xml)->toContain('ValueRank="1"');
        expect($xml)->toContain('IsOptional="true"');
    });

    it('builds UAVariableType with DataType', function () {
        $builder = new NodeSetXmlBuilder();
        $nodes = [
            [
                'nodeId' => 'ns=1;i=7001',
                'nodeClass' => NodeClass::VariableType->value,
                'browseName' => '1:CustomVarType',
                'displayName' => 'CustomVarType',
                'references' => [],
                'attributes' => ['DataType' => 'i=11'],
            ],
        ];

        $xml = $builder->build($nodes, []);

        expect($xml)->toContain('<UAVariableType');
        expect($xml)->toContain('DataType="i=11"');
    });

    it('builds Definition with browseName containing namespace prefix', function () {
        $builder = new NodeSetXmlBuilder();
        $nodes = [
            [
                'nodeId' => 'ns=1;i=3060',
                'nodeClass' => NodeClass::DataType->value,
                'browseName' => '1:PrefixedType',
                'displayName' => 'PrefixedType',
                'references' => [],
                'attributes' => [
                    'definition' => [
                        'fields' => [
                            ['name' => 'Val', 'dataType' => 'i=6'],
                        ],
                    ],
                ],
            ],
        ];

        $xml = $builder->build($nodes, []);

        // The Definition Name should strip the namespace prefix
        expect($xml)->toContain('Name="PrefixedType"');
    });

    it('builds empty NamespaceUris section when no URIs', function () {
        $builder = new NodeSetXmlBuilder();
        $xml = $builder->build([], []);

        expect($xml)->not->toContain('<NamespaceUris>');
    });

    it('output is valid XML', function () {
        $builder = new NodeSetXmlBuilder();
        $nodes = [
            [
                'nodeId' => 'ns=1;i=1',
                'nodeClass' => NodeClass::Object->value,
                'browseName' => '1:Test',
                'displayName' => 'Test',
                'references' => [],
                'attributes' => [],
            ],
        ];

        $xml = $builder->build($nodes, ['http://test/']);
        $parsed = simplexml_load_string($xml);

        expect($parsed)->not->toBeFalse();
    });

    it('describes unions, subtyped fields and the binary encoding', function () {
        $xml = (new NodeSetXmlBuilder())->build([[
            'nodeId' => 'ns=1;i=1',
            'nodeClass' => NodeClass::DataType->value,
            'browseName' => '1:Choice',
            'displayName' => 'Choice',
            'references' => [['referenceType' => 'i=45', 'isForward' => false, 'targetId' => 'i=12756']],
            'attributes' => ['definition' => ['isUnion' => true, 'encodingId' => 'ns=1;i=2', 'fields' => [
                ['name' => 'Any', 'dataType' => 'i=22', 'valueRank' => -1, 'isOptional' => false, 'allowSubTypes' => true],
            ]]],
        ]], ['urn:test']);

        expect($xml)->toContain('IsUnion="true"');
        expect($xml)->toContain('AllowSubTypes="true"');
        expect($xml)->toContain('<Reference ReferenceType="i=38">ns=1;i=2</Reference>');
    });

    it('writes the inherited fields only in the type that declares them', function () {
        $type = static fn (int $id, string $base, array $fields): array => [
            'nodeId' => "ns=1;i={$id}",
            'nodeClass' => NodeClass::DataType->value,
            'browseName' => "1:T{$id}",
            'displayName' => "T{$id}",
            'references' => [['referenceType' => 'i=45', 'isForward' => false, 'targetId' => $base]],
            'attributes' => ['definition' => ['fields' => array_map(
                static fn (string $name): array => ['name' => $name, 'dataType' => 'i=6', 'valueRank' => -1, 'isOptional' => false],
                $fields,
            )]],
        ];
        $xml = (new NodeSetXmlBuilder())->build([$type(1, 'i=22', ['A']), $type(2, 'ns=1;i=1', ['A', 'B'])], ['urn:test']);

        expect(substr_count($xml, '<Field Name="A"'))->toBe(1);
        expect(substr_count($xml, '<Field Name="B"'))->toBe(1);
    });
});
