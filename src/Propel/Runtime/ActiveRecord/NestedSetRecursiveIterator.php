<?php

/**
 * MIT License. This file is part of the Propel package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Propel\Runtime\ActiveRecord;

use Propel\Runtime\Exception\LogicException;
use RecursiveIterator;

use function implode;
use function is_object;
use function method_exists;
use function sprintf;

/**
 * Pre-order node iterator for Node objects.
 *
 * @author Heltem <heltem@o2php.com>
 *
 * @implements RecursiveIterator<(int|string), mixed>
 */
class NestedSetRecursiveIterator implements RecursiveIterator
{
    /**
     * @var object
     */
    protected object $topNode;

    /**
     * @var object|null
     */
    protected ?object $curNode;

    /**
     * @param object $node A model of a table with the nested_set behavior: typed as object, as generated models implement no nested-set interface.
     */
    public function __construct(object $node)
    {
        $this->topNode = $node;
        $this->curNode = $node;
    }

    /**
     * @return void
     */
    public function rewind(): void
    {
        $this->curNode = $this->topNode;
    }

    /**
     * @return bool
     */
    public function valid(): bool
    {
        return $this->curNode !== null;
    }

    /**
     * @psalm-suppress ReservedWord
     *
     * @return mixed
     */
    public function current(): mixed
    {
        return $this->curNode;
    }

    /**
     * @psalm-suppress ReservedWord
     *
     * @return string
     */
    public function key(): string
    {
        $node = $this->node();
        if (!method_exists($node, 'getAncestors')) {
            throw self::notANode($node, 'getAncestors');
        }
        $key = [];
        foreach ($node->getAncestors() as $ancestor) {
            $key[] = $ancestor->getPrimaryKey();
        }

        return implode('.', $key);
    }

    /**
     * @return void
     */
    public function next(): void
    {
        $node = $this->curNode;
        if ($node === null) {
            return;
        }
        if (!method_exists($node, 'hasNextSibling')) {
            throw self::notANode($node, 'hasNextSibling');
        }
        if (!method_exists($node, 'getNextSibling')) {
            throw self::notANode($node, 'getNextSibling');
        }
        $next = $node->hasNextSibling() ? $node->getNextSibling() : null;
        $this->curNode = is_object($next) ? $next : null;
    }

    /**
     * @return bool
     */
    public function hasChildren(): bool
    {
        $node = $this->node();
        if (!method_exists($node, 'hasChildren')) {
            throw self::notANode($node, 'hasChildren');
        }

        return $node->hasChildren() === true;
    }

    /**
     * @throws \Propel\Runtime\Exception\LogicException When the current node has no child.
     *
     * @return self
     */
    public function getChildren(): self
    {
        $node = $this->node();
        if (!method_exists($node, 'getFirstChild')) {
            throw self::notANode($node, 'getFirstChild');
        }
        $child = $node->getFirstChild();
        if (!is_object($child)) {
            throw new LogicException(sprintf('%s has no child: call getChildren() only when hasChildren() is true.', $node::class));
        }

        return new self($child);
    }

    /**
     * @throws \Propel\Runtime\Exception\LogicException When the iterator is past its last node.
     *
     * @return object
     */
    private function node(): object
    {
        if ($this->curNode === null) {
            throw new LogicException('The nested set iterator is past its last node.');
        }

        return $this->curNode;
    }

    /**
     * @param object $node
     * @param string $method The node method the iterator needs.
     *
     * @return \Propel\Runtime\Exception\LogicException
     */
    private static function notANode(object $node, string $method): LogicException
    {
        return new LogicException(sprintf('%s is not a nested set node: it has no %s() method.', $node::class, $method));
    }
}
