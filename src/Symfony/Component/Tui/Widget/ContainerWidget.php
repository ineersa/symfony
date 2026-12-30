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
    private const INDEX_THRESHOLD = 16;

    /** @var AbstractWidget[] */
    private array $children = [];
    /** @var array<int, int>|null Object id of each child mapped to the index of its first occurrence, built lazily */
    private ?array $childIndexes = null;
    private bool $verticallyExpanded = false;
    private ?bool $isVerticallyExpandedCache = null;
    private int $isVerticallyExpandedRevision = -1;
    // Children before $checked answered false, or the last of them true ($found), and have not changed since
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
        $index = \count($this->children);
        $this->children[] = $widget;
        // Register before attachChild(), which invalidates the child and notifies this container
        if (null !== $this->childIndexes) {
            $this->childIndexes[spl_object_id($widget)] ??= $index;
        }
        $this->attachChild($widget);
        $this->invalidate();

        return $this;
    }

    /**
     * @return $this
     */
    public function remove(AbstractWidget $widget): static
    {
        if (null !== $this->childIndexes) {
            $index = $this->childIndexes[spl_object_id($widget)] ?? null;
        } else {
            $found = array_search($widget, $this->children, true);
            $index = false === $found ? null : $found;
        }

        if (null === $index) {
            return $this;
        }

        $this->detachChild($widget);
        $this->rewindExpansionTo($index);
        if ($index === \count($this->children) - 1) {
            array_pop($this->children);
            if (null !== $this->childIndexes) {
                unset($this->childIndexes[spl_object_id($widget)]);
            } else {
                $this->maybeBuildChildIndexes();
            }
        } else {
            array_splice($this->children, $index, 1);
            $this->childIndexes = null;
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
        if (!$this->children) {
            return $this;
        }

        $this->checked = 0;
        $this->found = false;
        foreach ($this->children as $child) {
            $this->detachChild($child);
        }
        $this->children = [];
        $this->childIndexes = null;
        $this->checked = 0;
        $this->found = false;
        $this->invalidate();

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

        if (!(self::$nativeAll[static::class] ??= self::class === (new \ReflectionMethod($this, 'all'))->getDeclaringClass()->name)) {
            foreach ($this->all() as $child) {
                if ($child instanceof VerticallyExpandableInterface && $child->isVerticallyExpanded()) {
                    return $this->isVerticallyExpandedCache = true;
                }
            }

            return $this->isVerticallyExpandedCache = false;
        }

        // Snapshot children via copy-on-write so mid-query mutations cannot corrupt iteration
        $children = $this->children;
        $record = true;
        $expands = false;
        for ($i = $this->checked, $n = \count($children); $i < $n; ++$i) {
            $child = $children[$i];
            $expandable = $child instanceof VerticallyExpandableInterface;
            $expands = $expandable && $child->isVerticallyExpanded();
            // Stop recording if the child may change without invalidating $this, no longer belongs to $this, or mutated $this mid-query
            $record = $record && $i === $this->checked && $revision === $this->getRenderRevision() && $child->getParent() === $this
                && (!$expandable || (self::$nativeExpansion[$child::class] ??= self::class === (new \ReflectionMethod($child, 'isVerticallyExpanded'))->getDeclaringClass()->name));
            if ($record) {
                $this->checked = $i + 1;
                $this->found = $expands;
            }
            if ($expands) {
                break;
            }
        }

        if ($this->checked > 0) {
            $this->maybeBuildChildIndexes();
        }

        return $this->isVerticallyExpandedCache = $expands;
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

    /**
     * Records a child change so the next expansion query re-checks from its earliest position.
     *
     * @internal
     */
    final protected function childInvalidated(AbstractWidget $child): void
    {
        if (0 === $this->checked) {
            return;
        }

        if (null !== $this->childIndexes) {
            $this->rewindExpansionTo($this->childIndexes[spl_object_id($child)] ?? 0);

            return;
        }

        if (\count($this->children) > self::INDEX_THRESHOLD) {
            // Avoid linear scans on large unindexed lists (such as after a middle splice or batch append)
            $this->rewindExpansionTo(0);

            return;
        }

        $index = array_search($child, $this->children, true);
        $this->rewindExpansionTo(false === $index ? 0 : $index);
    }

    /**
     * Forgets recorded expansion answers from an index onward.
     *
     * @internal
     */
    final protected function rewindExpansionTo(int $index): void
    {
        if ($index < $this->checked) {
            $this->checked = $index;
            $this->found = false;
        }
    }

    private function maybeBuildChildIndexes(): void
    {
        if (null !== $this->childIndexes || \count($this->children) <= self::INDEX_THRESHOLD) {
            return;
        }

        $indexes = [];
        foreach ($this->children as $i => $child) {
            $indexes[spl_object_id($child)] ??= $i;
        }

        $this->childIndexes = $indexes;
    }
}
