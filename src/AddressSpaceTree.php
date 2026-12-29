<?php

declare(strict_types=1);

namespace PhpOpcua\Cli;

use PhpOpcua\Client\Exception\ServiceException;
use PhpOpcua\Client\OpcUaClientInterface;
use PhpOpcua\Client\Types\BrowseNode;
use PhpOpcua\Client\Types\NodeId;

/**
 * Browses a branch of the address space, keeping the children that the server lists but cannot browse.
 *
 * Servers do publish references to nodes that do not exist. The client's own browseRecursive() gives up on the
 * whole tree when it meets one; here the node stays in the tree without children.
 */
class AddressSpaceTree
{
    /** @var array<string, true> */
    private array $visited = [];

    public function __construct(private readonly OpcUaClientInterface $client)
    {
    }

    /**
     * @param NodeId $nodeId
     * @param int $maxDepth
     * @return BrowseNode[]
     *
     * @throws ServiceException If the starting node cannot be browsed.
     */
    public function browse(NodeId $nodeId, int $maxDepth): array
    {
        $this->visited = [];

        return $this->children($nodeId, $maxDepth);
    }

    /**
     * @param NodeId $nodeId
     * @param int $depth
     * @return BrowseNode[]
     */
    private function children(NodeId $nodeId, int $depth): array
    {
        $nodes = [];
        foreach ($this->client->browseAll($nodeId) as $ref) {
            $node = new BrowseNode($ref);
            $nodes[] = $node;

            $key = (string) $ref->nodeId;
            if (isset($this->visited[$key])) {
                continue;
            }
            $this->visited[$key] = true;

            if ($depth <= 1) {
                continue;
            }

            try {
                $children = $this->children($ref->nodeId, $depth - 1);
            } catch (ServiceException) {
                continue;
            }
            foreach ($children as $child) {
                $node->addChild($child);
            }
        }

        return $nodes;
    }
}
