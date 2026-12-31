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
    private bool $verticallyExpanded = false;
    private ?bool $isVerticallyExpandedCache = null;
    private int $isVerticallyExpandedRevision = -1;
    /** @var \WeakMap<self, object{checked: int, found: bool, indexes: array<int, int>}>|null Large-container expansion prefix and child-index state, keyed by object identity so clones and unserialized copies never inherit it */
    private static ?\WeakMap $expansionState = null;
    private static int $invalidationCount = 0;
    /** @var array<int, int> */
    private static array $evaluating = [];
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
        if (null !== self::$expansionState && null !== ($state = self::$expansionState[$this] ?? null)) {
            $state->indexes[spl_object_id($widget)] ??= $index;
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
        if (null !== self::$expansionState && null !== ($state = self::$expansionState[$this] ?? null)) {
            $index = $state->indexes[spl_object_id($widget)] ?? null;
        } else {
            $found = array_search($widget, $this->children, true);
            $index = false === $found ? null : $found;
        }

        if (null === $index) {
            return $this;
        }

        $revision = $this->getRenderRevision();
        $this->detachChild($widget);
        $this->rewindExpansionTo($index);
        if ($revision === $this->getRenderRevision() && $index === \count($this->children) - 1) {
            array_pop($this->children);
            if (null !== self::$expansionState && null !== ($state = self::$expansionState[$this] ?? null)) {
                unset($state->indexes[spl_object_id($widget)]);
            } else {
                $this->maybeBuildExpansionState(0, false);
            }
        } else {
            array_splice($this->children, $index, 1);
            if (null !== self::$expansionState) {
                unset(self::$expansionState[$this]);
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
        if (!$this->children) {
            return $this;
        }

        if (null !== self::$expansionState) {
            unset(self::$expansionState[$this]);
        }
        foreach ($this->children as $child) {
            $this->detachChild($child);
        }
        $this->children = [];
        if (null !== self::$expansionState) {
            unset(self::$expansionState[$this]);
        }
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
            if (self::$evaluating && isset(self::$evaluating[spl_object_id($this)])) {
                // Returning an unfinished same-revision value; prevent enclosing scans from recording it
                ++self::$invalidationCount;
            }

            return $this->isVerticallyExpandedCache;
        }

        $this->isVerticallyExpandedRevision = $revision;

        $state = null !== self::$expansionState ? (self::$expansionState[$this] ?? null) : null;
        if ($this->verticallyExpanded || ($state?->found ?? false)) {
            return $this->isVerticallyExpandedCache = true;
        }

        $id = spl_object_id($this);
        self::$evaluating[$id] = (self::$evaluating[$id] ?? 0) + 1;
        try {
            $nativeAll = self::$nativeAll[static::class] ??= self::class === (new \ReflectionMethod($this, 'all'))->getDeclaringClass()->name;
            if (!$nativeAll || (null === $state && \count($this->children) <= self::INDEX_THRESHOLD)) {
                foreach ($nativeAll ? $this->children : $this->all() as $child) {
                    if ($child instanceof VerticallyExpandableInterface && $child->isVerticallyExpanded()) {
                        return $this->isVerticallyExpandedCache = true;
                    }
                }

                return $this->isVerticallyExpandedCache = false;
            }

            // Snapshot children via copy-on-write so mid-query mutations cannot corrupt iteration
            $children = $this->children;
            $invalidation = self::$invalidationCount;
            $checked = $state->checked ?? 0;
            $found = false;
            $record = true;
            $expands = false;
            for ($i = $checked, $n = \count($children); $i < $n; ++$i) {
                $child = $children[$i];
                $expandable = $child instanceof VerticallyExpandableInterface;
                $expands = $expandable && $child->isVerticallyExpanded();
                // Stop recording if the child may change without invalidating $this, no longer belongs to $this, or mutated $this mid-query
                $record = $record && $invalidation === self::$invalidationCount && $revision === $this->getRenderRevision() && $child->getParent() === $this
                    && (!$expandable || (self::$nativeExpansion[$child::class] ??= self::class === (new \ReflectionMethod($child, 'isVerticallyExpanded'))->getDeclaringClass()->name));
                if ($record) {
                    $checked = $i + 1;
                    $found = $expands;
                }
                if ($expands) {
                    break;
                }
            }

            if ($invalidation === self::$invalidationCount && $revision === $this->getRenderRevision()) {
                if (null !== $state) {
                    $state->checked = $checked;
                    $state->found = $found;
                } elseif ($checked > self::INDEX_THRESHOLD && 2 * $checked >= $n) {
                    // Only index once at least half the list was already scanned so index construction stays O(checked)
                    $this->maybeBuildExpansionState($checked, $found);
                }
            }

            return $this->isVerticallyExpandedCache = $expands;
        } finally {
            if (0 === --self::$evaluating[$id]) {
                unset(self::$evaluating[$id]);
            }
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

    /**
     * Records a child change so the next expansion query re-checks from its earliest position.
     *
     * @internal
     */
    final protected function childInvalidated(AbstractWidget $child): void
    {
        ++self::$invalidationCount;
        if (null === self::$expansionState || null === ($state = self::$expansionState[$this] ?? null) || 0 === $state->checked) {
            return;
        }

        $index = $state->indexes[spl_object_id($child)] ?? 0;
        if ($index < $state->checked) {
            $state->checked = $index;
            $state->found = false;
        }
    }

    /**
     * Forgets recorded expansion answers from an index onward.
     *
     * @internal
     */
    final protected function rewindExpansionTo(int $index): void
    {
        ++self::$invalidationCount;
        if (null !== self::$expansionState && null !== ($state = self::$expansionState[$this] ?? null) && $index < $state->checked) {
            $state->checked = $index;
            $state->found = false;
        }
    }

    private function maybeBuildExpansionState(int $checked, bool $found): void
    {
        if (isset(self::$expansionState[$this]) || \count($this->children) <= self::INDEX_THRESHOLD) {
            return;
        }

        $indexes = [];
        foreach ($this->children as $i => $child) {
            $indexes[spl_object_id($child)] ??= $i;
        }

        self::$expansionState ??= new \WeakMap();
        self::$expansionState[$this] = (object) ['checked' => $checked, 'found' => $found, 'indexes' => $indexes];
    }
}
