<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Widget;

use Symfony\Component\Tui\Exception\LogicException;
use Symfony\Component\Tui\Render\RenderContext;

/**
 * Container widget that groups child widgets with optional styling.
 *
 * Supports:
 * - Vertical or horizontal layout (via Style::direction)
 * - Gap between children (via Style::gap)
 * - Padding, border, background via Style
 * - Vertically expandable children
 *
 * Layout direction and gap are style properties, configurable via
 * stylesheets or inline styles:
 *
 *     $container->setStyle(new Style(direction: Direction::Horizontal, gap: 1));
 *
 * Or via stylesheet rules:
 *
 *     $stylesheet->addRule('.panes', new Style(direction: Direction::Horizontal, gap: 2));
 *
 * Layout and chrome rendering is handled by the Renderer.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class ContainerWidget extends AbstractWidget implements WidgetContainerInterface, VerticallyExpandableInterface
{
    /** @var AbstractWidget[] */
    private array $children = [];
    /** @var array<int, int> Object id of each child => index of its first occurrence */
    private array $childIndexes = [];
    private bool $verticallyExpanded = false;
    private ?bool $isVerticallyExpandedCache = null;
    private int $isVerticallyExpandedRevision = -1;
    private int $checked = 0;
    private bool $found = false;
    /** @var array<class-string, bool> */
    private static array $nativeAll = [];
    /** @var array<class-string, bool> */
    private static array $nativeExpansion = [];

    /**
     * @return $this
     */
    public function add(AbstractWidget $widget): static
    {
        $this->children[] = $widget;
        // Registered first, as attaching the child invalidates it
        $this->childIndexes[spl_object_id($widget)] ??= \count($this->children) - 1;
        $this->attachChild($widget);
        $this->invalidate();

        return $this;
    }

    /**
     * @return $this
     */
    public function remove(AbstractWidget $widget): static
    {
        $index = $this->childIndexes[spl_object_id($widget)] ?? null;
        if (null === $index) {
            return $this;
        }

        $this->detachChild($widget);
        $this->rewindExpansionTo($index);
        if ($index === \count($this->children) - 1) {
            array_pop($this->children);
            unset($this->childIndexes[spl_object_id($widget)]);
        } else {
            array_splice($this->children, $index, 1);
            $this->childIndexes = [];
            foreach ($this->children as $i => $child) {
                $this->childIndexes[spl_object_id($child)] ??= $i;
            }
        }
        $this->invalidate();

        return $this;
    }

    /**
     * Remove all child widgets.
     *
     * @return $this
     */
    public function clear(): static
    {
        foreach ($this->children as $child) {
            $this->detachChild($child);
        }
        if ($this->children) {
            $this->children = $this->childIndexes = [];
            $this->checked = 0;
            $this->found = false;
            $this->invalidate();
        }

        return $this;
    }

    /**
     * Get all child widgets.
     *
     * @return AbstractWidget[]
     */
    public function all(): array
    {
        return $this->children;
    }

    /**
     * Set whether the container should fill available height.
     *
     * @return $this
     */
    public function expandVertically(bool $expand): static
    {
        if ($this->verticallyExpanded !== $expand) {
            $this->verticallyExpanded = $expand;
            $this->invalidate();
        }

        return $this;
    }

    /**
     * Check if the container should fill available height.
     *
     * Returns true if explicitly set, or if any child needs to expand vertically.
     * This allows vertical expansion to propagate up automatically from descendants.
     */
    public function isVerticallyExpanded(): bool
    {
        $revision = $this->getRenderRevision();
        if ($this->isVerticallyExpandedRevision === $revision) {
            return $this->isVerticallyExpandedCache;
        }

        $this->isVerticallyExpandedRevision = $revision;

        if ($this->verticallyExpanded || $this->found) {
            return $this->isVerticallyExpandedCache = true;
        }

        $children = $this->all();
        if (!(self::$nativeAll[static::class] ??= self::class === (new \ReflectionMethod($this, 'all'))->getDeclaringClass()->name)) {
            foreach ($children as $child) {
                if ($child instanceof VerticallyExpandableInterface && $child->isVerticallyExpanded()) {
                    return $this->isVerticallyExpandedCache = true;
                }
            }

            return $this->isVerticallyExpandedCache = false;
        }

        // The children before $checked answered false, or the last of them true, and none of them changed since
        $certify = true;
        for ($i = $this->checked, $n = \count($children); $i < $n; ++$i) {
            $child = $children[$i];
            $expands = $child instanceof VerticallyExpandableInterface && $child->isVerticallyExpanded();
            // The proof stops at a child whose changes may not invalidate this container, or that changed while it was asked
            $certify = $certify && $i === $this->checked && $revision === $this->getRenderRevision() && $child->getParent() === $this
                && (self::$nativeExpansion[$child::class] ??= !$child instanceof VerticallyExpandableInterface || self::class === (new \ReflectionMethod($child, 'isVerticallyExpanded'))->getDeclaringClass()->name);
            if ($certify) {
                $this->checked = $i + 1;
                $this->found = $expands;
            }
            if ($expands) {
                return $this->isVerticallyExpandedCache = true;
            }
        }

        return $this->isVerticallyExpandedCache = false;
    }

    /**
     * Records the change of a child, so that the next expansion query asks it and the children after it again.
     *
     * @internal
     */
    public function childInvalidated(AbstractWidget $child): void
    {
        $this->rewindExpansionTo($this->childIndexes[spl_object_id($child)] ?? 0);
    }

    /**
     * Forgets the answers of the children from an index on.
     *
     * @internal
     */
    public function rewindExpansionTo(int $index): void
    {
        if ($index < $this->checked) {
            $this->checked = $index;
            $this->found = false;
        }
    }

    /**
     * Not called in the standard rendering pipeline.
     *
     * The Renderer dispatches all ContainerWidget instances to
     * renderContainer(), which owns layout (direction, gap) and chrome
     * (padding, border, background). This method only exists to satisfy
     * the abstract contract from AbstractWidget.
     *
     * @return string[]
     */
    public function render(RenderContext $context): array
    {
        throw new LogicException(\sprintf('"%s" rendering is handled by the Renderer via "renderContainer()"; this method should never be called directly.', static::class));
    }
}
