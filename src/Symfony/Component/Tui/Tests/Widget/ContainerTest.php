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
use Symfony\Component\Tui\Exception\LogicException;
use Symfony\Component\Tui\Focus\FocusManager;
use Symfony\Component\Tui\Input\Keybindings;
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

    public function testExpansionAnswersMatchAScanOfTheChildrenAfterManyMutations()
    {
        self::$seed = 20261230;
        $root = new ContainerWidget();
        $containers = [$root];
        $explicit = [spl_object_id($root) => false];
        $leaves = [];
        for ($i = 0; $i < 8; ++$i) {
            $root->add($branch = new ContainerWidget());
            $containers[] = $branch;
            $explicit[spl_object_id($branch)] = false;
            $branch->add($leaves[] = new TextWidget("leaf $i"));
            $branch->add($containers[] = $nested = new ContainerWidget());
            $explicit[spl_object_id($nested)] = false;
            $nested->add($leaves[] = new TextWidget("nested $i"));
        }
        $revisions = $answers = [];
        foreach ($containers as $container) {
            $revisions[spl_object_id($container)] = -1;
            $answers[spl_object_id($container)] = false;
        }

        for ($step = 0; $step < 400; ++$step) {
            $container = $containers[self::pick(\count($containers))];
            $children = $container->all();
            switch (self::pick(7)) {
                case 0:
                    $explicit[spl_object_id($container)] = (bool) self::pick(2);
                    $container->expandVertically($explicit[spl_object_id($container)]);
                    break;
                case 1:
                    $container->add($leaves[] = new TextWidget("added $step"));
                    break;
                case 2:
                    $container->add($leaves[self::pick(\count($leaves))]);
                    break;
                case 3:
                    $container->remove($leaves[self::pick(\count($leaves))]);
                    break;
                case 4:
                    if ($children) {
                        $container->remove($children[\count($children) - 1]);
                    }
                    break;
                case 5:
                    if ($root !== $container && 0 === self::pick(20)) {
                        $container->clear();
                    }
                    break;
                default:
                    $container->invalidate();
            }

            // Like the stock query, a container answers from its cache until something invalidates it
            $expected = [];
            foreach ($containers as $container) {
                $id = spl_object_id($container);
                $expected[$id] = $revisions[$id] === $container->getRenderRevision() ? $answers[$id]
                    : $explicit[$id] || self::expandsByChildren($container);
            }
            foreach ($containers as $container) {
                $id = spl_object_id($container);
                $this->assertSame($expected[$id], $container->isVerticallyExpanded(), "step $step");
                $revisions[$id] = $container->getRenderRevision();
                $answers[$id] = $expected[$id];
            }
        }
    }

    public function testAChildThatStopsExpandingIsAskedAgain()
    {
        $container = new ContainerWidget();
        $container->add(new TextWidget('a'));
        $container->add($child = (new ContainerWidget())->expandVertically(true));
        $container->add(new TextWidget('b'));

        $this->assertTrue($container->isVerticallyExpanded());
        $child->expandVertically(false);
        $this->assertFalse($container->isVerticallyExpanded());
        $child->expandVertically(true);
        $this->assertTrue($container->isVerticallyExpanded());
    }

    public function testADuplicateChildCountsFromItsFirstOccurrence()
    {
        $container = new ContainerWidget();
        $container->add($child = new ContainerWidget());
        $container->add($other = new TextWidget('other'));
        $container->add($child);
        $this->assertSame([$child, $other, $child], $container->all());

        $child->expandVertically(true);
        $this->assertTrue($container->isVerticallyExpanded());
        $container->remove($child);
        $this->assertSame([$other, $child], $container->all());
        $this->assertTrue($container->isVerticallyExpanded());

        // The removed occurrence released the child, whose changes no longer reach the container
        $child->expandVertically(false);
        $container->add($after = new TextWidget('after'));
        $this->assertFalse($container->isVerticallyExpanded());
        $child->expandVertically(true);
        $container->invalidate();
        $this->assertTrue($container->isVerticallyExpanded());
        $container->remove($child);
        $this->assertSame([$other, $after], $container->all());
        $this->assertFalse($container->isVerticallyExpanded());
    }

    public function testRemovingAMiddleChildKeepsTheAnswersOfTheChildrenAfterIt()
    {
        $container = new ContainerWidget();
        $container->add(new TextWidget('a'));
        $container->add($first = (new ContainerWidget())->expandVertically(true));
        $container->add($second = (new ContainerWidget())->expandVertically(true));
        $this->assertTrue($container->isVerticallyExpanded());

        $container->remove($first);
        $first->expandVertically(false);
        $this->assertTrue($container->isVerticallyExpanded());
        $second->expandVertically(false);
        $this->assertFalse($container->isVerticallyExpanded());
        $second->expandVertically(true);
        $this->assertTrue($container->isVerticallyExpanded());
    }

    public function testRemovingTheLastChildAndAddingItAgainAsksIt()
    {
        $container = new ContainerWidget();
        $container->add($first = new TextWidget('a'));
        $container->add($child = new ContainerWidget());
        $container->add($last = new TextWidget('b'));
        $this->assertFalse($container->isVerticallyExpanded());

        $container->remove($child);
        $container->add($child->expandVertically(true));
        $this->assertSame([$first, $last, $child], $container->all());
        $this->assertTrue($container->isVerticallyExpanded());
        $container->remove($child);
        $this->assertSame([$first, $last], $container->all());
        $this->assertFalse($container->isVerticallyExpanded());
    }

    public function testAHiddenChildStillExpandsTheContainer()
    {
        $container = new ContainerWidget();
        $container->add($child = (new ContainerWidget())->expandVertically(true));
        $child->setStyle((new Style())->withHidden());

        $this->assertTrue($container->isVerticallyExpanded());
        $child->expandVertically(false);
        $this->assertFalse($container->isVerticallyExpanded());
    }

    public function testAContainerWithACustomAllAsksTheChildrenItReturns()
    {
        $container = new FilteringTestContainer();
        $container->add(new TextWidget('a'));
        $container->add((new ContainerWidget())->expandVertically(true));
        $this->assertTrue($container->isVerticallyExpanded());

        $container->hiddenFromEnd = 1;
        $container->invalidate();
        $this->assertFalse($container->isVerticallyExpanded());
        $container->hiddenFromEnd = 0;
        $container->add(new TextWidget('b'));
        $this->assertTrue($container->isVerticallyExpanded());
    }

    public function testAMutatorDoesNotReadTheIndexOfASubclassBeforeItIsUpdated()
    {
        $container = new IndexingTestContainer();
        $container->add($child = (new ContainerWidget())->expandVertically(true));
        $this->assertSame([$child], $container->all());
        $this->assertTrue($container->isVerticallyExpanded());

        $container->remove($child);
        $this->assertSame([], $container->all());
        $this->assertFalse($container->isVerticallyExpanded());
        $container->add($child->expandVertically(false));
        $this->assertSame([$child], $container->all());
        $child->expandVertically(true);
        $this->assertTrue($container->isVerticallyExpanded());
    }

    public function testADetachedSubtreeIsAskedAgainOnceRelinked()
    {
        $terminal = new VirtualTerminal(80, 24);
        $tui = new Tui(null, $terminal);
        $tree = new WidgetTree($tui, new Keybindings(), new FocusManager($this->createStub(RenderRequestorInterface::class)), new Renderer(), $terminal, $tui->getEventDispatcher());
        $root = new ContainerWidget();
        $root->add($middle = new ContainerWidget());
        $root->add($other = new TextWidget('other'));
        $middle->add($inner = new ContainerWidget());
        $tree->attach($root, null);
        $this->assertFalse($root->isVerticallyExpanded());

        $tree->detach($middle);
        $inner->expandVertically(true);
        $tree->attach($middle, $root);
        $other->invalidate();
        $this->assertTrue($root->isVerticallyExpanded());

        $tree->detach($middle);
        $inner->expandVertically(false);
        $tree->attach($middle, $root);
        $other->invalidate();
        $this->assertFalse($root->isVerticallyExpanded());
    }

    public function testAnOpaqueExpansionGetterIsAskedAgainOnlyAfterTheContainerChanges()
    {
        $container = new ContainerWidget();
        $container->add(new TextWidget('a'));
        $container->add($opaque = new OpaqueExpansionTestWidget('opaque'));
        $this->assertFalse($container->isVerticallyExpanded());
        $this->assertSame(1, $opaque->asks);

        $opaque->expanded = true;
        $this->assertFalse($container->isVerticallyExpanded());
        $this->assertSame(1, $opaque->asks);
        $container->add(new TextWidget('b'));
        $this->assertTrue($container->isVerticallyExpanded());
        $this->assertSame(2, $opaque->asks);
    }

    public function testAChangeMadeWhileAskingAChildIsSeenByTheNextQuery()
    {
        $container = new ContainerWidget();
        $container->add($sibling = new ContainerWidget());
        $container->add($opaque = new OpaqueExpansionTestWidget('opaque'));
        $container->add(new TextWidget('after'));
        $opaque->expandsWhileAsked = $sibling;

        // The sibling is asked before the opaque child expands it
        $this->assertFalse($container->isVerticallyExpanded());
        $this->assertTrue($container->isVerticallyExpanded());
    }

    public function testAChildThatMovedToAnotherContainerIsAskedAgainByThePreviousOne()
    {
        $first = new ContainerWidget();
        $first->add($child = new ContainerWidget());
        $this->assertFalse($first->isVerticallyExpanded());

        $second = new ContainerWidget();
        $second->add($child);
        $child->expandVertically(true);
        $first->add(new TextWidget('after'));
        $this->assertTrue($first->isVerticallyExpanded());
        $this->assertTrue($second->isVerticallyExpanded());
    }

    /** Deterministic, unlike random_int(), so a failure reproduces from the seed */
    private static int $seed = 1;

    private static function pick(int $max): int
    {
        self::$seed = (48271 * self::$seed) % 2147483647;

        return self::$seed % $max;
    }

    private static function expandsByChildren(ContainerWidget $container): bool
    {
        foreach ($container->all() as $child) {
            if ($child instanceof VerticallyExpandableInterface && $child->isVerticallyExpanded()) {
                return true;
            }
        }

        return false;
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
final class FilteringTestContainer extends ContainerWidget
{
    public int $hiddenFromEnd = 0;

    public function all(): array
    {
        $children = parent::all();

        return $this->hiddenFromEnd ? \array_slice($children, 0, -$this->hiddenFromEnd) : $children;
    }
}

/** @internal */
final class IndexingTestContainer extends ContainerWidget
{
    /** @var array<int, AbstractWidget> */
    private array $indexed = [];
    private bool $mutating = false;

    public function add(AbstractWidget $widget): static
    {
        $this->mutating = true;
        try {
            $return = parent::add($widget);
        } finally {
            $this->mutating = false;
        }
        $this->indexed[spl_object_id($widget)] = $widget;

        return $return;
    }

    public function remove(AbstractWidget $widget): static
    {
        $this->mutating = true;
        try {
            $return = parent::remove($widget);
        } finally {
            $this->mutating = false;
        }
        unset($this->indexed[spl_object_id($widget)]);

        return $return;
    }

    public function all(): array
    {
        if ($this->mutating) {
            throw new LogicException('The index is not up to date while a child is added or removed.');
        }

        return array_values($this->indexed);
    }
}

/** @internal */
final class OpaqueExpansionTestWidget extends TextWidget implements VerticallyExpandableInterface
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
        $this->expandsWhileAsked?->expandVertically(true);

        return $this->expanded;
    }
}
