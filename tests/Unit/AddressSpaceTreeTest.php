<?php

declare(strict_types=1);

use PhpOpcua\Cli\AddressSpaceTree;
use PhpOpcua\Client\Exception\ServiceException;
use PhpOpcua\Client\Testing\MockClient;
use PhpOpcua\Client\Types\LocalizedText;
use PhpOpcua\Client\Types\NodeClass;
use PhpOpcua\Client\Types\NodeId;
use PhpOpcua\Client\Types\QualifiedName;
use PhpOpcua\Client\Types\ReferenceDescription;

function treeRef(int $id): ReferenceDescription
{
    return new ReferenceDescription(
        referenceTypeId: NodeId::numeric(0, 35),
        isForward: true,
        nodeId: NodeId::numeric(1, $id),
        browseName: new QualifiedName(1, "N{$id}"),
        displayName: new LocalizedText(null, "N{$id}"),
        nodeClass: NodeClass::Object,
        typeDefinition: null,
    );
}

describe('AddressSpaceTree', function () {

    it('keeps a child that does not exist, without children, and goes on', function () {
        $client = MockClient::create()
            ->onBrowse('i=84', fn () => [treeRef(1), treeRef(2)])
            ->onBrowse('ns=1;i=1', fn () => throw new ServiceException('Browse failed: BadNodeIdUnknown', 0x80340000))
            ->onBrowse('ns=1;i=2', fn () => [treeRef(3)]);

        $tree = (new AddressSpaceTree($client))->browse(NodeId::numeric(0, 84), 5);

        expect($tree)->toHaveCount(2);
        expect($tree[0]->hasChildren())->toBeFalse();
        expect((string) $tree[1]->getChildren()[0]->reference->nodeId)->toBe('ns=1;i=3');
    });

    it('fails when the starting node does not exist', function () {
        $client = MockClient::create()
            ->onBrowse('i=84', fn () => throw new ServiceException('Browse failed: BadNodeIdUnknown', 0x80340000));

        (new AddressSpaceTree($client))->browse(NodeId::numeric(0, 84), 5);
    })->throws(ServiceException::class);

    it('stops at the requested depth and does not follow loops', function () {
        $client = MockClient::create()
            ->onBrowse('i=84', fn () => [treeRef(1)])
            ->onBrowse('ns=1;i=1', fn () => [treeRef(2)])
            ->onBrowse('ns=1;i=2', fn () => [treeRef(1)]);
        $tree = new AddressSpaceTree($client);

        expect($tree->browse(NodeId::numeric(0, 84), 1)[0]->hasChildren())->toBeFalse();

        $looped = $tree->browse(NodeId::numeric(0, 84), 50)[0]->getChildren()[0]->getChildren()[0];
        expect((string) $looped->reference->nodeId)->toBe('ns=1;i=1');
        expect($looped->hasChildren())->toBeFalse();
    });
});
