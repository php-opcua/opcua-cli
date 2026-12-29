<?php

declare(strict_types=1);

use PhpOpcua\Cli\Commands\GenerateNodesetCommand;
use PhpOpcua\Cli\Output\ConsoleOutput;
use PhpOpcua\Client\ClientBuilder;
use PhpOpcua\Client\Encoding\BinaryDecoder;
use PhpOpcua\Client\Encoding\BinaryEncoder;
use PhpOpcua\Client\Exception\EncodingException;
use PhpOpcua\Client\Repository\ExtensionObjectRepository;
use PhpOpcua\Client\Types\BuiltinType;
use PhpOpcua\Client\Types\ExtensionObject;
use PhpOpcua\Client\Types\LocalizedText;
use PhpOpcua\Client\Types\NodeId;
use PhpOpcua\Client\Types\Variant;

const STRUCTURES_NS = 'GeneratedStructures';

/**
 * Generate the fixture once and make its classes loadable.
 *
 * @return array{dir: string, code: int, errors: string}
 */
function generatedStructures(): array
{
    static $result = null;
    if ($result !== null) {
        return $result;
    }

    $dir = sys_get_temp_dir() . '/opcua_structures_' . bin2hex(random_bytes(4));
    $stdout = tmpfile();
    $stderr = tmpfile();
    $code = (new GenerateNodesetCommand())->execute(
        new ClientBuilder(),
        [__DIR__ . '/../Fixtures/Structures/Test.Structures.NodeSet2.xml'],
        ['output' => $dir, 'namespace' => STRUCTURES_NS],
        new ConsoleOutput($stdout, $stderr),
    );
    rewind($stderr);

    spl_autoload_register(static function (string $class) use ($dir): void {
        if (str_starts_with($class, STRUCTURES_NS . '\\')) {
            $file = $dir . '/' . strtr(substr($class, strlen(STRUCTURES_NS) + 1), '\\', '/') . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
    register_shutdown_function(static function () use ($dir): void {
        foreach (array_merge(glob($dir . '/*/*.php') ?: [], glob($dir . '/*.php') ?: []) as $file) {
            unlink($file);
        }
        foreach (glob($dir . '/*') ?: [] as $sub) {
            rmdir($sub);
        }
        rmdir($dir);
    });

    return $result = ['dir' => $dir, 'code' => $code, 'errors' => (string) stream_get_contents($stderr)];
}

function structureClass(string $name): string
{
    generatedStructures();

    return STRUCTURES_NS . '\\Types\\' . $name;
}

function encodeStructure(string $name, object $value): string
{
    generatedStructures();
    $encoder = new BinaryEncoder();
    (new (STRUCTURES_NS . "\\Codecs\\{$name}Codec")())->encode($encoder, $value);

    return bin2hex($encoder->getBuffer());
}

function decodeStructure(string $name, string $hex): object
{
    generatedStructures();
    $decoder = new BinaryDecoder((string) hex2bin($hex));
    $value = (new (STRUCTURES_NS . "\\Codecs\\{$name}Codec")())->decode($decoder);
    expect($decoder->getRemainingLength())->toBe(0);

    return $value;
}

describe('generate:nodeset — structure encoding', function () {

    it('puts the inherited fields first and marks the optional ones in a mask', function (array $values, string $hex) {
        $class = structureClass('LabelledPoint');

        expect(encodeStructure('LabelledPoint', new $class(...$values)))->toBe($hex);
        expect(decodeStructure('LabelledPoint', $hex))->toEqual(new $class(...$values));
    })->with([
        'none' => [['X' => 1, 'Y' => 2, 'Label' => null, 'Size' => 3, 'Tags' => null], '00000000' . '01000000' . '02000000' . '0300'],
        'first' => [['X' => 1, 'Y' => 2, 'Label' => 'a', 'Size' => 3, 'Tags' => null], '01000000' . '01000000' . '02000000' . '0100000061' . '0300'],
        'both' => [['X' => 1, 'Y' => 2, 'Label' => 'a', 'Size' => 3, 'Tags' => ['b']], '03000000' . '01000000' . '02000000' . '0100000061' . '0300' . '01000000' . '0100000062'],
    ]);

    it('refuses unknown bits in the mask', function () {
        decodeStructure('LabelledPoint', '04000000' . '01000000' . '02000000' . '0300');
    })->throws(EncodingException::class, 'unknown optional fields');

    it('encodes a union as the position of its field and the value', function (array $values, int $position, string $hex) {
        $class = structureClass('Choice');
        if (isset($values['Place'])) {
            $values['Place'] = new (structureClass('Point'))(...$values['Place']);
        }

        expect(encodeStructure('Choice', new $class(...$values)))->toBe($hex);
        expect(decodeStructure('Choice', $hex))->toEqual(new $class(...$values, SwitchField: $position));
    })->with([
        'nothing' => [[], 0, '00000000'],
        'first' => [['Number' => 7], 1, '01000000' . '07000000'],
        'structure' => [['Place' => ['X' => 1, 'Y' => 2]], 3, '03000000' . '01000000' . '02000000'],
    ]);

    it('tells a union field holding null from an empty union', function () {
        $value = decodeStructure('Choice', '02000000' . 'ffffffff');

        expect($value->SwitchField)->toBe(2);
        expect($value->Text)->toBeNull();
        expect(encodeStructure('Choice', $value))->toBe('02000000' . 'ffffffff');
    });

    it('refuses an unknown union field', function () {
        decodeStructure('Choice', '04000000');
    })->throws(EncodingException::class, 'unknown union field 4');

    it('encodes every kind of field as its type requires', function () {
        $point = structureClass('Point');
        $state = STRUCTURES_NS . '\\Enums\\State';
        $value = new (structureClass('Everything'))(
            Position: new $point(1, 2),
            Path: [new $point(3, 4)],
            State: $state::On,
            Flags: 3,
            Bits: new (structureClass('Bits'))("\x01", "\x01"),
            Unit: new (structureClass('EUInformation'))('u', 5, new LocalizedText(null, 'm'), new LocalizedText(null, null)),
            Any: new Variant(BuiltinType::Byte, 9),
            Amount: new Variant(BuiltinType::Int16, 8),
            Base: new ExtensionObject(NodeId::numeric(1, 6), 1, 'z'),
            Loose: new ExtensionObject(NodeId::numeric(1, 101), 1, 'y'),
            Role: 1,
            Foreign: new (structureClass('Point_2'))(1.0),
            _2nd: null,
        );
        $hex = implode('', [
            '01000000' . '02000000',
            '01000000' . '03000000' . '04000000',
            '01000000',
            '03',
            '0100000001' . '0100000001',
            '0100000075' . '05000000' . '02010000006d' . '00',
            '0309',
            '040800',
            '01010600' . '01' . '010000007a',
            '01016500' . '01' . '0100000079',
            '01000000',
            '0000803f',
            '0000000000000000',
        ]);

        expect(encodeStructure('Everything', $value))->toBe($hex);

        $decoded = decodeStructure('Everything', $hex);
        expect($decoded->Position)->toEqual(new $point(1, 2));
        expect($decoded->State)->toBe($state::On);
        expect($decoded->Role)->toBeInstanceOf(STRUCTURES_NS . '\\Enums\\ApplicationType');
        expect($decoded->Unit->UnitId)->toBe(5);
        expect($decoded->_2nd)->toBeNull();
        expect(encodeStructure('Everything', $decoded))->toBe($hex);
    });

    it('keeps an enumeration value that the specification does not list', function () {
        $value = decodeStructure('Everything', '0100000002000000' . '00000000' . '63000000' . '00' . str_repeat('ffffffff', 2) . 'ffffffff' . '00000000' . '0000' . '0309' . '0309' . '000000' . '000000' . '00000000' . '00000000' . str_repeat('00', 8));

        expect($value->State)->toBe(99);
    });

    it('gives a structure without own fields the inherited ones', function () {
        expect(decodeStructure('Derived', '0100000061')->Id)->toBe('a');
    });

    it('avoids the names that PHP reserves', function () {
        $value = decodeStructure('Class_', '05000000' . '01000000' . '0100000061');

        expect($value->_this)->toBe(5);
        expect($value->Names)->toBe(['a']);
        expect(encodeStructure('Class_', $value))->toBe('05000000' . '01000000' . '0100000061');
    });

    it('refuses an array longer than the data', function () {
        decodeStructure('Class_', '05000000' . 'ffffff7f' . '0100000061');
    })->throws(EncodingException::class, 'longer than the data');

    it('limits how deep a structure that contains itself can nest', function () {
        $nested = decodeStructure('Tree', '01000000' . '01000000' . '00000000');
        expect($nested->Branches[0]->Branches[0]->Branches)->toBe([]);
        expect(encodeStructure('Tree', $nested))->toBe('01000000' . '01000000' . '00000000');

        expect(fn () => decodeStructure('Tree', str_repeat('01000000', 1000)))->toThrow(EncodingException::class, 'nested more than 64');
        expect(decodeStructure('Tree', str_repeat('01000000', 63) . '00000000')->Branches)->toHaveCount(1);
    });

    it('leaves out the structures it cannot encode and says why', function () {
        ['dir' => $dir, 'code' => $code, 'errors' => $errors] = generatedStructures();

        expect($code)->toBe(0);
        expect($errors)->toContain('Skipped Lost: the type of field What is unknown');
        expect($errors)->toContain('Skipped HoldsLost: it contains Lost');
        expect($errors)->toContain('Skipped Matrix: field Cells is a multidimensional array');
        expect($errors)->toContain('Skipped Orphan: the type it derives from is unknown');
        foreach (['Lost', 'HoldsLost', 'Matrix', 'AbstractBase', 'Orphan'] as $name) {
            expect(is_file("{$dir}/Types/{$name}.php"))->toBeFalse();
        }
    });
});

describe('generate:nodeset — codec registration', function () {

    it('registers the codecs under the binary encoding, not the DataType', function () {
        generatedStructures();
        $repository = new ExtensionObjectRepository();
        (new (STRUCTURES_NS . '\\TestStructuresRegistrar')())->registerCodecs($repository);

        expect($repository->has(NodeId::parse('ns=1;i=101')))->toBeTrue();
        expect($repository->has(NodeId::parse('ns=1;i=103')))->toBeTrue();
        expect($repository->has(NodeId::parse('ns=1;i=102')))->toBeFalse();
        expect($repository->has(NodeId::parse('ns=1;i=1')))->toBeFalse();
    });

    it('follows the namespace indexes of the server', function () {
        generatedStructures();
        $class = STRUCTURES_NS . '\\TestStructuresRegistrar';
        $repository = new ExtensionObjectRepository();
        $registrar = new $class(namespaceArray: ['http://opcfoundation.org/UA/', 'urn:server', 'urn:other', 'urn:test:structures']);
        $registrar->registerCodecs($repository);

        expect($repository->has(NodeId::parse('ns=3;i=101')))->toBeTrue();
        expect($repository->has(NodeId::parse('ns=1;i=101')))->toBeFalse();
        expect($registrar->getEnumMappings())->toHaveKey('ns=3;i=11');

        $elsewhere = new $class(namespaceArray: ['http://opcfoundation.org/UA/']);
        $empty = new ExtensionObjectRepository();
        $elsewhere->registerCodecs($empty);
        expect($empty->has(NodeId::parse('ns=1;i=101')))->toBeFalse();
        expect($elsewhere->getEnumMappings())->toBe([]);
    });

    it('does not map option sets to enumerations', function () {
        generatedStructures();
        $mappings = (new (STRUCTURES_NS . '\\TestStructuresRegistrar')())->getEnumMappings();

        expect($mappings)->toHaveKey('ns=1;i=11')->not->toHaveKey('ns=1;i=12')->not->toHaveKey('ns=1;i=13');
    });
});
