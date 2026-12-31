<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Widget;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Focus\FocusManager;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Render\RenderRequestorInterface;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\BorderPattern;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Tui\Widget\VerticallyExpandableInterface;
use Symfony\Component\Tui\Widget\WidgetTree;

class ContainerTest extends TestCase
{
    public function testRender()
    {
        $container = new ContainerWidget();
        $container->add(new TextWidget('First'));
        $container->add(new TextWidget('Second'));

        $lines = $this->renderContainer($container);

        $content = implode("\n", $lines);
        $this->assertStringContainsString('First', $content);
        $this->assertStringContainsString('Second', $content);
    }

    public function testRenderEmpty()
    {
        $container = new ContainerWidget();
        $lines = $this->renderContainer($container);

        $this->assertSame([], $lines);
    }

    public function testRenderEmptyWithBorder()
    {
        $container = new ContainerWidget();
        $container->setStyle(new Style(border: Border::all(1)));

        $lines = $this->renderContainer($container);

        $stripped = array_map(static fn ($l) => AnsiUtils::stripAnsiCodes($l), $lines);
        // Should have at least a top and bottom border line
        $this->assertGreaterThanOrEqual(2, \count($stripped));
        $this->assertStringContainsString('┌', $stripped[0]);
        $this->assertStringContainsString('└', $stripped[\count($stripped) - 1]);
    }

    public function testRenderEmptyWithPadding()
    {
        $container = new ContainerWidget();
        $container->setStyle(new Style(padding: new Padding(1, 0, 1, 0)));

        $lines = $this->renderContainer($container);

        // An empty container with vertical padding should still render padding lines
        $this->assertCount(2, $lines);
    }

    public function testRenderAllChildrenHiddenWithBorder()
    {
        $container = new ContainerWidget();
        $container->setStyle(new Style(border: Border::all(1)));
        $container->add(new TextWidget('Hidden')->setStyle(new Style(hidden: true)));

        $lines = $this->renderContainer($container);

        $stripped = array_map(static fn ($l) => AnsiUtils::stripAnsiCodes($l), $lines);
        $this->assertStringContainsString('┌', $stripped[0]);
        $this->assertStringContainsString('└', $stripped[\count($stripped) - 1]);
    }

    public function testRenderWithGap()
    {
        $container = new ContainerWidget();
        $container->setStyle(new Style(gap: 2));
        $container->add(new TextWidget('Top'));
        $container->add(new TextWidget('Bottom'));

        $lines = $this->renderContainer($container);

        // Should have at least 4 lines (Top + 2 gap + Bottom)
        $this->assertGreaterThanOrEqual(4, \count($lines));
    }

    public function testNestedContainers()
    {
        $outer = new ContainerWidget();
        $inner = new ContainerWidget();

        $inner->add(new TextWidget('Nested'));
        $outer->add(new TextWidget('Outer'));
        $outer->add($inner);

        $lines = $this->renderContainer($outer);
        $content = implode("\n", $lines);

        $this->assertStringContainsString('Outer', $content);
        $this->assertStringContainsString('Nested', $content);
    }

    public function testGapBetweenChildren()
    {
        $container = new ContainerWidget()->setStyle(new Style(gap: 2));
        $container->add(new TextWidget('First'));
        $container->add(new TextWidget('Second'));
        $container->add(new TextWidget('Third'));

        $lines = $this->renderContainer($container);

        // With gap=2, we expect: First, 2 empty lines, Second, 2 empty lines, Third
        // That's 3 text lines + 4 gap lines = 7 total (assuming each Text renders 1 line)
        $this->assertCount(7, $lines);
        $this->assertStringContainsString('First', $lines[0]);
        $this->assertSame('', trim($lines[1]));
        $this->assertSame('', trim($lines[2]));
        $this->assertStringContainsString('Second', $lines[3]);
        $this->assertSame('', trim($lines[4]));
        $this->assertSame('', trim($lines[5]));
        $this->assertStringContainsString('Third', $lines[6]);
    }

    public function testGapWithSingleChild()
    {
        $container = new ContainerWidget()->setStyle(new Style(gap: 2));
        $container->add(new TextWidget('Only'));

        $lines = $this->renderContainer($container);

        // With single child, no gap should be added
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('Only', $lines[0]);
    }

    public function testGapWithNoChildren()
    {
        $container = new ContainerWidget()->setStyle(new Style(gap: 2));
        $lines = $this->renderContainer($container);

        $this->assertSame([], $lines);
    }

    public function testHorizontalDirectionRendersSingleLine()
    {
        $container = new ContainerWidget()->setStyle(new Style(direction: Direction::Horizontal));
        $container->add(new TextWidget('Left'));
        $container->add(new TextWidget('Right'));

        $lines = $this->renderContainer($container);

        $this->assertCount(1, $lines);
        $this->assertStringContainsString('Left', $lines[0]);
        $this->assertStringContainsString('Right', $lines[0]);
    }

    public function testHorizontalDirectionWithGap()
    {
        $container = new ContainerWidget()->setStyle(new Style(direction: Direction::Horizontal, gap: 2));
        $container->add(new TextWidget('Left'));
        $container->add(new TextWidget('Right'));

        $lines = $this->renderContainer($container);

        $this->assertCount(1, $lines);
        $line = AnsiUtils::stripAnsiCodes($lines[0]);
        $this->assertMatchesRegularExpression('/Left\s{2,}Right/', $line);
    }

    public function testStyleWithPadding()
    {
        // [1, 2] = top/bottom: 1, left/right: 2
        $container = new ContainerWidget()->setStyle(Style::padding([1, 2]));
        $container->add(new TextWidget('Hello'));

        $lines = $this->renderContainer($container);

        // Should have: 1 top padding + 1 content + 1 bottom padding = 3 lines
        $this->assertCount(3, $lines);
        // Content line should contain 'Hello'
        $this->assertStringContainsString('Hello', $lines[1]);
    }

    public function testStyleWithBackground()
    {
        $container = new ContainerWidget()->setStyle(Style::padding([0, 1])->withBackground('blue'));
        $container->add(new TextWidget('Hi'));

        $lines = $this->renderContainer($container, 20);

        // Should contain background color code
        $this->assertStringContainsString("\x1b[44m", $lines[0]);
    }

    public function testStyleWithGap()
    {
        $container = new ContainerWidget()->setStyle(Style::padding([0])->withGap(1));
        $container->add(new TextWidget('First'));
        $container->add(new TextWidget('Second'));

        $lines = $this->renderContainer($container);

        // Should have: First, 1 gap line, Second = 3 lines
        $this->assertCount(3, $lines);
        $this->assertStringContainsString('First', $lines[0]);
        $this->assertSame('', trim($lines[1]));
        $this->assertStringContainsString('Second', $lines[2]);
    }

    public function testRenderWithinWidth()
    {
        // [1, 2] = top/bottom: 1, left/right: 2
        $container = new ContainerWidget()->setStyle(Style::padding([1, 2]));
        $container->add(new TextWidget('This is some longer text that should wrap'));

        $width = 30;
        $lines = $this->renderContainer($container, $width);

        foreach ($lines as $i => $line) {
            $lineWidth = AnsiUtils::visibleWidth($line);
            $this->assertLessThanOrEqual(
                $width,
                $lineWidth,
                \sprintf('Line %d exceeds width: %d > %d', $i, $lineWidth, $width),
            );
        }
    }

    public function testGapViaStylesheet()
    {
        $container = new ContainerWidget()->addStyleClass('spaced');
        $container->add(new TextWidget('First'));
        $container->add(new TextWidget('Second'));

        $root = new ContainerWidget();
        $root->expandVertically(true);
        $root->add($container);

        $stylesheet = new StyleSheet([
            '.spaced' => new Style(gap: 2),
        ]);
        $renderer = new Renderer($stylesheet);
        $lines = $renderer->renderFrame($root, 40, 24)->toArray();

        // With gap=2: First, 2 empty lines, Second = 4 total
        $this->assertCount(4, $lines);
        $this->assertStringContainsString('First', $lines[0]);
        $this->assertStringContainsString('Second', $lines[3]);
    }

    public function testDirectionViaStylesheet()
    {
        $container = new ContainerWidget()->addStyleClass('horizontal');
        $container->add(new TextWidget('Left'));
        $container->add(new TextWidget('Right'));

        $root = new ContainerWidget();
        $root->expandVertically(true);
        $root->add($container);

        $stylesheet = new StyleSheet([
            '.horizontal' => new Style(direction: Direction::Horizontal),
        ]);
        $renderer = new Renderer($stylesheet);
        $lines = $renderer->renderFrame($root, 40, 24)->toArray();

        $this->assertCount(1, $lines);
        $this->assertStringContainsString('Left', $lines[0]);
        $this->assertStringContainsString('Right', $lines[0]);
    }

    public function testResponsiveDirectionViaBreakpoint()
    {
        $container = new ContainerWidget()->addStyleClass('panes');
        $container->add(new TextWidget('A'));
        $container->add(new TextWidget('B'));

        $root = new ContainerWidget();
        $root->expandVertically(true);
        $root->add($container);

        $stylesheet = new StyleSheet([
            '.panes' => new Style(direction: Direction::Vertical),
        ]);
        $stylesheet->addBreakpoint(100, '.panes', new Style(direction: Direction::Horizontal));

        $renderer = new Renderer($stylesheet);

        // Narrow terminal: vertical (2 lines)
        $lines = $renderer->renderFrame($root, 60, 24)->toArray();
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('A', $lines[0]);
        $this->assertStringContainsString('B', $lines[1]);

        // Wide terminal: horizontal (1 line)
        $lines = $renderer->renderFrame($root, 120, 24)->toArray();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('A', $lines[0]);
        $this->assertStringContainsString('B', $lines[0]);
    }

    /**
     * @return iterable<string, array{?StyleSheet}>
     */
    public static function hiddenWidgetProvider(): iterable
    {
        yield 'via instance style' => [null];
        yield 'via stylesheet' => [new StyleSheet(['.hide-me' => new Style(hidden: true)])];
    }

    #[DataProvider('hiddenWidgetProvider')]
    public function testHiddenWidgetIsNotRendered(?StyleSheet $stylesheet)
    {
        $container = new ContainerWidget();
        $container->add(new TextWidget('Visible'));
        $hiddenWidget = new TextWidget('Hidden');
        if (null !== $stylesheet) {
            $hiddenWidget->addStyleClass('hide-me');
        } else {
            $hiddenWidget->setStyle(new Style(hidden: true));
        }
        $container->add($hiddenWidget);
        $container->add(new TextWidget('Also Visible'));

        $root = new ContainerWidget();
        $root->expandVertically(true);
        $root->add($container);

        $renderer = new Renderer($stylesheet);
        $lines = $renderer->renderFrame($root, 40, 24)->toArray();

        $text = implode("\n", array_map(static fn ($l) => AnsiUtils::stripAnsiCodes($l), $lines));
        $this->assertStringContainsString('Visible', $text);
        $this->assertStringNotContainsString('Hidden', $text);
        $this->assertStringContainsString('Also Visible', $text);
    }

    public function testHiddenWidgetTakesNoVerticalSpace()
    {
        $container = new ContainerWidget()->setStyle(new Style(gap: 1));
        $container->add(new TextWidget('A'));
        $container->add(new TextWidget('B')->setStyle(new Style(hidden: true)));
        $container->add(new TextWidget('C'));

        $root = new ContainerWidget();
        $root->expandVertically(true);
        $root->add($container);

        $renderer = new Renderer();
        $lines = $renderer->renderFrame($root, 40, 24)->toArray();

        // A + gap + C = 3 lines (no gap for the hidden widget)
        $this->assertCount(3, $lines);
        $this->assertStringContainsString('A', AnsiUtils::stripAnsiCodes($lines[0]));
        $this->assertStringContainsString('C', AnsiUtils::stripAnsiCodes($lines[2]));
    }

    public function testHiddenWidgetTakesNoHorizontalSpace()
    {
        $container = new ContainerWidget()->setStyle(new Style(direction: Direction::Horizontal));
        $container->add(new TextWidget('Left'));
        $container->add(new TextWidget('Middle')->setStyle(new Style(hidden: true)));
        $container->add(new TextWidget('Right'));

        $root = new ContainerWidget();
        $root->expandVertically(true);
        $root->add($container);

        $renderer = new Renderer();
        $lines = $renderer->renderFrame($root, 40, 24)->toArray();

        // Hidden widget should not take column space: the visible widgets should share the full width
        $this->assertCount(1, $lines);
        $stripped = AnsiUtils::stripAnsiCodes($lines[0]);
        $this->assertStringContainsString('Left', $stripped);
        $this->assertStringNotContainsString('Middle', $stripped);
        $this->assertStringContainsString('Right', $stripped);

        // Each visible child gets 20 columns (40/2)
        $leftPos = mb_strpos($stripped, 'Left');
        $rightPos = mb_strpos($stripped, 'Right');
        $this->assertSame(0, $leftPos);
        $this->assertSame(20, $rightPos);
    }

    public function testHiddenWidgetViaBreakpoint()
    {
        $container = new ContainerWidget();
        $container->add(new TextWidget('Always'));
        $container->add(new TextWidget('Mobile Only')->addStyleClass('mobile-hint'));

        $root = new ContainerWidget();
        $root->expandVertically(true);
        $root->add($container);

        $stylesheet = new StyleSheet();
        // Hide the hint on wide terminals
        $stylesheet->addBreakpoint(100, '.mobile-hint', new Style(hidden: true));

        $renderer = new Renderer($stylesheet);

        // Narrow: both visible
        $lines = $renderer->renderFrame($root, 60, 24)->toArray();
        $text = implode("\n", array_map(static fn ($l) => AnsiUtils::stripAnsiCodes($l), $lines));
        $this->assertStringContainsString('Always', $text);
        $this->assertStringContainsString('Mobile Only', $text);

        // Wide: hint hidden
        $lines = $renderer->renderFrame($root, 120, 24)->toArray();
        $text = implode("\n", array_map(static fn ($l) => AnsiUtils::stripAnsiCodes($l), $lines));
        $this->assertStringContainsString('Always', $text);
        $this->assertStringNotContainsString('Mobile Only', $text);
    }

    public function testHiddenFalseOverridesInheritedHidden()
    {
        $container = new ContainerWidget();
        $container->add(new TextWidget('Visible')->addStyleClass('item')->setStyle(new Style(hidden: false)));

        $root = new ContainerWidget();
        $root->expandVertically(true);
        $root->add($container);

        $stylesheet = new StyleSheet([
            '.item' => new Style(hidden: true),
        ]);
        $renderer = new Renderer($stylesheet);
        $lines = $renderer->renderFrame($root, 40, 24)->toArray();

        $text = implode("\n", array_map(static fn ($l) => AnsiUtils::stripAnsiCodes($l), $lines));
        $this->assertStringContainsString('Visible', $text);
    }

    public function testHiddenContainerHidesAllChildren()
    {
        $inner = new ContainerWidget();
        $inner->add(new TextWidget('Child A'));
        $inner->add(new TextWidget('Child B'));
        $inner->setStyle(new Style(hidden: true));

        $container = new ContainerWidget();
        $container->add(new TextWidget('Before'));
        $container->add($inner);
        $container->add(new TextWidget('After'));

        $root = new ContainerWidget();
        $root->expandVertically(true);
        $root->add($container);

        $renderer = new Renderer();
        $lines = $renderer->renderFrame($root, 40, 24)->toArray();

        $text = implode("\n", array_map(static fn ($l) => AnsiUtils::stripAnsiCodes($l), $lines));
        $this->assertStringContainsString('Before', $text);
        $this->assertStringNotContainsString('Child A', $text);
        $this->assertStringNotContainsString('Child B', $text);
        $this->assertStringContainsString('After', $text);
    }

    public function testBeforeRenderIsCalledByRenderer()
    {
        $text = new TextWidget('initial');
        $container = new BeforeRenderTestContainer();
        $container->targetText = $text;
        $container->add($text);

        $lines = $this->renderContainer($container);

        $content = implode("\n", $lines);
        // beforeRender() should have updated the text before rendering
        $this->assertStringContainsString('updated by beforeRender', $content);
        $this->assertStringNotContainsString('initial', $content);
    }

    public function testChildrenStylesAppliedByRenderer()
    {
        // Child has padding: the Renderer should apply it as chrome
        $child = new TextWidget('Padded');
        $child->setStyle(new Style(padding: new Padding(0, 0, 0, 4)));

        $container = new ContainerWidget();
        $container->add($child);

        $lines = $this->renderContainer($container);

        // The text should be indented by 4 characters (left padding)
        $content = implode("\n", array_map(static fn ($l) => AnsiUtils::stripAnsiCodes($l), $lines));
        $this->assertStringContainsString('    Padded', $content);
    }

    public function testBorderOuterStyleInheritsFromGrandparent()
    {
        // Grandparent has a green background; intermediate container has no
        // background (only gap). The border of the leaf widget should use
        // the green background from the grandparent as the outer style,
        // so border characters reset to green (42) rather than default (49).
        $innerStyle = new Style()
            ->withBackground(Color::from('black'))
            ->withBorder([1], BorderPattern::fromName(BorderPattern::NORMAL))
        ;

        $child = new TextWidget('Hello');
        $child->setStyle($innerStyle);

        // Intermediate container with gap only (no color/background)
        $middle = new ContainerWidget();
        $middle->setStyle(new Style(gap: 1));
        $middle->add($child);

        // Outer container with green background
        $outer = new ContainerWidget();
        $outer->setStyle(new Style()->withBackground(Color::from('green')));
        $outer->add($middle);

        $root = new ContainerWidget();
        $root->expandVertically(true);
        $root->add($outer);

        $renderer = new Renderer();
        $lines = $renderer->renderFrame($root, 30, 10)->toArray();

        $borderLine = $lines[0];

        // After the border corner "┌" with black bg (\e[40m), the border should
        // reset to green bg (\e[42m); not default bg (\e[49m); because the
        // outer style inherits the green background from the grandparent
        $this->assertStringContainsString("\x1b[40m┌\x1b[39m\x1b[42m", $borderLine, 'Border should reset to green (grandparent) background, not default');
        $this->assertStringNotContainsString("\x1b[40m┌\x1b[39m\x1b[49m", $borderLine, 'Border should not reset to default background');
    }

    public function testContainerWithGapAndBeforeRender()
    {
        $text1 = new TextWidget('First');
        $text2 = new TextWidget('');
        $container = new BeforeRenderTestContainer();
        $container->targetText = $text2;
        $container->setStyle(new Style(gap: 1));
        $container->add($text1);
        $container->add($text2);

        $lines = $this->renderContainer($container, 40);

        $stripped = array_map(static fn ($l) => AnsiUtils::stripAnsiCodes($l), $lines);

        // First and "updated" text should both be present with a gap between them
        $firstIdx = null;
        $updatedIdx = null;
        for ($i = 0; $i < \count($stripped); ++$i) {
            if (str_contains($stripped[$i], 'First')) {
                $firstIdx = $i;
            }
            if (str_contains($stripped[$i], 'updated by beforeRender')) {
                $updatedIdx = $i;
            }
        }

        // Gap of 1 means there should be exactly 1 line between them
        $this->assertSame(2, $updatedIdx - $firstIdx, 'Gap of 1 should produce 1 blank line between children');
    }

    public function testExpansionUpdatesAcrossMutationsDuplicatesAndTailRestore()
    {
        $container = new ContainerWidget();
        $items = [];
        for ($i = 0; $i < 20; ++$i) {
            $items[] = $item = new TextWidget('item '.$i);
            $container->add($item);
        }
        $first = (new ContainerWidget())->expandVertically(true);
        $dup = (new ContainerWidget())->expandVertically(true);
        $container->add($first)->add($dup)->add($other = new TextWidget('other'))->add($dup);
        $this->assertTrue($container->isVerticallyExpanded());

        $container->remove($items[5]);
        $container->remove($first);
        $first->expandVertically(false);
        $this->assertTrue($container->isVerticallyExpanded());

        $container->remove($dup);
        $all = $container->all();
        $this->assertSame($dup, $all[\count($all) - 1]);
        $this->assertSame($other, $all[\count($all) - 2]);
        $this->assertTrue($container->isVerticallyExpanded());

        $dup->expandVertically(false);
        $container->add($live = new ContainerWidget());
        $this->assertFalse($container->isVerticallyExpanded());
        $container->remove($live);
        $container->add(new TextWidget('chunk'));
        $container->add($live->expandVertically(true));
        $this->assertTrue($container->isVerticallyExpanded());
        $live->expandVertically(false);
        $this->assertFalse($container->isVerticallyExpanded());

        $container->clear();
        $this->assertSame([], $container->all());
        $this->assertFalse($container->isVerticallyExpanded());
        $this->assertNull($live->getParent());
    }

    public function testMutationDoesNotQueryChildExpansion()
    {
        $container = new ContainerWidget();
        $opaque = new OpaqueExpansionTestWidget();
        $container->add($opaque)->expandVertically(true)->expandVertically(false);
        $opaque->invalidate();
        $container->remove($opaque)->add($opaque)->clear();

        $this->assertSame(0, $opaque->asks);
    }

    public function testCustomAllAndInheritedContainersTrackExpansion()
    {
        $inherited = new class extends ContainerWidget {
            public function __construct()
            {
                $this->setStyle((new Style())->withGap(1));
            }
        };
        for ($i = 0; $i < 20; ++$i) {
            $inherited->add(new TextWidget('row '.$i));
        }
        $inherited->add($live = new ContainerWidget());
        $this->assertFalse($inherited->isVerticallyExpanded());
        $live->expandVertically(true);
        $this->assertTrue($inherited->isVerticallyExpanded());
        $live->expandVertically(false);
        $this->assertFalse($inherited->isVerticallyExpanded());

        $filtered = new class extends ContainerWidget {
            public int $hiddenFromEnd = 0;

            public function all(): array
            {
                $children = parent::all();

                return $this->hiddenFromEnd ? \array_slice($children, 0, -$this->hiddenFromEnd) : $children;
            }
        };
        $filtered->add(new TextWidget('a'))->add((new ContainerWidget())->expandVertically(true));
        $this->assertTrue($filtered->isVerticallyExpanded());
        $filtered->hiddenFromEnd = 1;
        $filtered->invalidate();
        $this->assertFalse($filtered->isVerticallyExpanded());
        $filtered->hiddenFromEnd = 0;
        $filtered->add(new TextWidget('b'));
        $this->assertTrue($filtered->isVerticallyExpanded());

        $keyed = new class extends ContainerWidget {
            public function all(): array
            {
                $out = [];
                foreach (array_reverse(parent::all()) as $i => $child) {
                    $out[10 + $i * 5] = $child;
                }

                return $out;
            }
        };
        $keyed->add($child = new ContainerWidget())->add(new TextWidget('tail'));
        $this->assertFalse($keyed->isVerticallyExpanded());
        $child->expandVertically(true);
        $this->assertTrue($keyed->isVerticallyExpanded());
        $child->expandVertically(false);
        $this->assertFalse($keyed->isVerticallyExpanded());
    }

    public function testOpaqueGettersAndMidQuerySideEffects()
    {
        $opaqueContainer = new class extends ContainerWidget {
            public bool $expanded = false;
            public int $asks = 0;

            public function isVerticallyExpanded(): bool
            {
                ++$this->asks;

                return $this->expanded || parent::isVerticallyExpanded();
            }
        };
        $opaqueLeaf = new OpaqueExpansionTestWidget();
        $sibling = new ContainerWidget();
        $tail = new TextWidget('tail');
        $container = $this->createPaddedContainer()->add($sibling)->add($opaqueContainer)->add($opaqueLeaf)->add($tail);

        $this->assertFalse($container->isVerticallyExpanded());
        $this->assertSame(1, $opaqueContainer->asks);

        $opaqueContainer->expanded = true;
        $this->assertFalse($container->isVerticallyExpanded());
        $tail->setText('tail 2');
        $this->assertTrue($container->isVerticallyExpanded());
        $this->assertSame(2, $opaqueContainer->asks);

        $opaqueContainer->expanded = false;
        $opaqueLeaf->expanded = true;
        $tail->setText('tail 3');
        $this->assertTrue($container->isVerticallyExpanded());

        $opaqueLeaf->expanded = false;
        $opaqueLeaf->expandsWhileAsked = $sibling;
        $tail->setText('tail 4');
        $this->assertFalse($container->isVerticallyExpanded());
        $this->assertTrue($container->isVerticallyExpanded());
    }

    public function testOwnershipDetachRelinkAndOnDetachHooks()
    {
        $terminal = new VirtualTerminal(80, 24);
        $tui = new Tui(null, $terminal);
        $tree = new WidgetTree($tui, new Keybindings(), new FocusManager($this->createStub(RenderRequestorInterface::class)), new Renderer(), $terminal, $tui->getEventDispatcher());

        $root = new ContainerWidget();
        $middle = (new ContainerWidget())->add($inner = new ContainerWidget());
        $root->add($middle)->add($other = new TextWidget('other'));
        $tree->attach($root, null);
        $this->assertFalse($root->isVerticallyExpanded());

        $tree->detach($middle);
        $inner->expandVertically(true);
        $tree->attach($middle, $root);
        $other->invalidate();
        $this->assertTrue($root->isVerticallyExpanded());
        $tree->detach($root);

        $first = new ContainerWidget();
        $second = new ContainerWidget();
        for ($i = 0; $i < 20; ++$i) {
            $first->add(new TextWidget('a '.$i));
            $second->add(new TextWidget('b '.$i));
        }
        $first->add($shared = new ContainerWidget());
        $this->assertFalse($first->isVerticallyExpanded());
        $second->add($shared);
        $shared->expandVertically(true);
        $first->add(new TextWidget('after'));
        $this->assertTrue($first->isVerticallyExpanded());
        $this->assertTrue($second->isVerticallyExpanded());
        $first->remove($shared);
        $shared->expandVertically(false);
        $second->invalidate();
        $this->assertFalse($first->isVerticallyExpanded());
        $this->assertFalse($second->isVerticallyExpanded());

        $container = (new ContainerWidget())->add($earlier = new ContainerWidget());
        for ($i = 0; $i < 18; ++$i) {
            $container->add(new TextWidget('row '.$i));
        }
        $observed = null;
        $hooked = new class extends ContainerWidget {
            public ?\Closure $callback = null;

            protected function onDetach(): void
            {
                if (null !== $this->callback) {
                    ($this->callback)();
                }
            }
        };
        $hooked->expandVertically(true);
        $hooked->callback = static function () use ($container, $earlier, &$observed): void {
            $observed = $container->isVerticallyExpanded();
            $earlier->expandVertically(true);
        };
        $container->add($hooked)->add(new TextWidget('tail'));
        $tree->attach($container, null);
        $this->assertTrue($container->isVerticallyExpanded());
        $container->remove($hooked);
        $this->assertTrue($observed);
        $this->assertTrue($container->isVerticallyExpanded());
        $earlier->expandVertically(false);
        $this->assertFalse($container->isVerticallyExpanded());

        $hooked->expandVertically(false);
        $hooked->callback = static function (): void {
            throw new \RuntimeException('detach failed');
        };
        $container->add($hooked)->add(new TextWidget('end'));
        $this->assertFalse($container->isVerticallyExpanded());
        try {
            $container->remove($hooked);
            $this->fail('Expected detach exception.');
        } catch (\RuntimeException $e) {
            $this->assertSame('detach failed', $e->getMessage());
        }
        $hooked->callback = null;
        $container->add($hooked);
        $hooked->expandVertically(true);
        $this->assertTrue($container->isVerticallyExpanded());
        $tree->detach($container);

        $ownerA = (new ContainerWidget())->add($sharedTree = new ContainerWidget());
        $tui->add($ownerB = $this->createPaddedContainer());
        $ownerB->add($sharedTree);
        $this->assertFalse($ownerB->isVerticallyExpanded());
        $tui->add($ownerA);
        $sharedTree->expandVertically(true);
        $ownerB->add(new TextWidget('tail'));
        $this->assertTrue($ownerB->isVerticallyExpanded());

        $reparentTarget = $this->createPaddedContainer();
        $reparentSource = (new ContainerWidget())->add($hooked);
        $hooked->expandVertically(false);
        $hooked->callback = static function () use ($reparentTarget, $hooked): void {
            $hooked->callback = null;
            $reparentTarget->add($hooked);
            $reparentTarget->isVerticallyExpanded();
        };
        $tui->add($reparentSource);
        $reparentSource->remove($hooked);
        $hooked->expandVertically(true);
        $reparentTarget->add(new TextWidget('tail'));
        $this->assertTrue($reparentTarget->isVerticallyExpanded());

        $mutated = new ContainerWidget();
        $siblings = [];
        for ($i = 0; $i < 17; ++$i) {
            $mutated->add($siblings[] = new TextWidget('s'.$i));
        }
        $hooked->expandVertically(false);
        $hooked->callback = static function () use ($mutated, $siblings, $hooked): void {
            $hooked->callback = null;
            $mutated->remove($siblings[0]);
            $mutated->add($hooked);
            $mutated->isVerticallyExpanded();
        };
        $mutated->add($hooked);
        $tui->add($mutated);
        $this->assertFalse($mutated->isVerticallyExpanded());
        $mutated->remove($hooked);
        $this->assertCount(17, $mutated->all());
        $mutated->remove($hooked);
        $this->assertSame(\array_slice($siblings, 1), $mutated->all());
    }

    public function testClonedAndUnserializedContainersResetExpansionState()
    {
        $original = (new ContainerWidget())->add($child = new ContainerWidget());
        $this->assertFalse($original->isVerticallyExpanded());
        $cloned = clone $original;
        $child->expandVertically(true);
        $cloned->add(new TextWidget('tail'));
        $this->assertTrue($cloned->isVerticallyExpanded());

        $expanded = (new ContainerWidget())->add($expandedChild = (new ContainerWidget())->expandVertically(true));
        $this->assertTrue($expanded->isVerticallyExpanded());
        $clonedExpanded = clone $expanded;
        $expandedChild->expandVertically(false);
        $clonedExpanded->add(new TextWidget('tail'));
        $this->assertFalse($clonedExpanded->isVerticallyExpanded());

        $chainedChild = new ContainerWidget();
        $first = (new ContainerWidget())->add($chainedChild);
        $this->assertFalse($first->isVerticallyExpanded());
        $second = clone $first;
        $first->remove($chainedChild);
        unset($first);
        $third = clone $second;
        $chainedChild->expandVertically(true);
        $third->add(new TextWidget('tail'));
        $this->assertTrue($third->isVerticallyExpanded());

        $largeChild = new ContainerWidget();
        $large = (new ContainerWidget())->add($largeChild);
        for ($i = 0; $i < 20; ++$i) {
            $large->add(new TextWidget('row '.$i));
        }
        $this->assertFalse($large->isVerticallyExpanded());
        $largeClone = clone $large;
        $large->remove($largeChild);
        unset($large);
        $largeSecondClone = clone $largeClone;
        $largeChild->expandVertically(true);
        $largeSecondClone->add(new TextWidget('tail'));
        $this->assertTrue($largeSecondClone->isVerticallyExpanded());

        $list = new ContainerWidget();
        for ($i = 0; $i < 20; ++$i) {
            $list->add(new ContainerWidget());
        }
        $this->assertFalse($list->isVerticallyExpanded());
        $copy = unserialize(serialize($list));
        $children = $copy->all();
        $copy->remove($children[19]);
        $this->assertCount(19, $copy->all());
        $this->assertSame(\array_slice($children, 0, 19), $copy->all());
        $children[0]->expandVertically(true);
        $this->assertTrue($copy->isVerticallyExpanded());
        $children[0]->expandVertically(false);
        $this->assertFalse($copy->isVerticallyExpanded());
    }

    public function testReentrantExpansionQueryFromCustomAll()
    {
        $parent = $this->createPaddedContainer(16);
        $child = new class extends ContainerWidget {
            public bool $ask = false;

            public function all(): array
            {
                if ($this->ask) {
                    $this->getParent()->isVerticallyExpanded();
                }

                return parent::all();
            }
        };
        $child->add($leaf = new ContainerWidget());
        $parent->add($child);

        $this->assertFalse($parent->isVerticallyExpanded());
        $leaf->expandVertically(true);
        $child->ask = true;
        $this->assertTrue($child->isVerticallyExpanded());
        $child->ask = false;
        $parent->invalidate();
        $this->assertTrue($parent->isVerticallyExpanded());

        $leaf->expandVertically(false);
        $child->ask = true;
        $this->assertFalse($child->isVerticallyExpanded());
        $child->ask = false;
        $parent->invalidate();
        $this->assertFalse($parent->isVerticallyExpanded());
    }

    private function createPaddedContainer(int $count = 17): ContainerWidget
    {
        $container = new ContainerWidget();
        for ($i = 0; $i < $count; ++$i) {
            $container->add(new TextWidget('row '.$i));
        }

        return $container;
    }

    /**
     * @return string[]
     */
    private function renderContainer(ContainerWidget $container, int $columns = 40, int $rows = 24): array
    {
        $root = new ContainerWidget();
        $root->expandVertically(true);
        $root->add($container);
        $renderer = new Renderer();

        return $renderer->renderFrame($root, $columns, $rows)->toArray();
    }
}

/**
 * Test helper: a ContainerWidget subclass that updates child state in beforeRender().
 *
 * @internal
 */
class BeforeRenderTestContainer extends ContainerWidget
{
    public ?TextWidget $targetText = null;

    public function beforeRender(): void
    {
        if (null !== $this->targetText) {
            $this->targetText->setText('updated by beforeRender');
        }
    }
}

/** @internal */
final class OpaqueExpansionTestWidget extends AbstractWidget implements VerticallyExpandableInterface
{
    public bool $expanded = false;
    public int $asks = 0;
    public ?ContainerWidget $expandsWhileAsked = null;

    public function expandVertically(bool $expand): static
    {
        $this->expanded = $expand;

        return $this;
    }

    public function isVerticallyExpanded(): bool
    {
        ++$this->asks;
        if (null !== $this->expandsWhileAsked) {
            $target = $this->expandsWhileAsked;
            $this->expandsWhileAsked = null;
            $target->expandVertically(true);
        }

        return $this->expanded;
    }

    public function render(RenderContext $context): array
    {
        return ['opaque'];
    }
}
