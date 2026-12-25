<?php

declare(strict_types=1);

/*
 * Mindful A11y extension for TYPO3 integrating accessibility tools into the backend.
 * Copyright (C) 2026  Mindful Markup, Felix Spittel
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 */

namespace MindfulMarkup\MindfulA11y\Tests\Functional\ViewHelpers;

use MindfulMarkup\MindfulA11y\Domain\Model\StructureAnalysisTicket;
use MindfulMarkup\MindfulA11y\Enum\HeadingType;
use MindfulMarkup\MindfulA11y\Tca\HeadingTypeItemsProcessor;
use MindfulMarkup\MindfulA11y\ViewHelpers\Heading\DescendantViewHelper;
use MindfulMarkup\MindfulA11y\ViewHelpers\HeadingViewHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Fluid\Core\Rendering\RenderingContextFactory;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use TYPO3Fluid\Fluid\View\TemplateView;

/**
 * Renders the heading ViewHelper family through real Fluid to pin the relation
 * cascade: registration-despite-suppression, verbatim child types (incl. h1),
 * nested descendant composition, sibling semantics and the container-side child-type
 * coordinates and suppressed-container markers that make the container row editable
 * in the module.
 */
final class HeadingViewHelperTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['install'];

    protected array $testExtensionsToLoad = [
        'mindfulmarkup/mindfula11y',
        // Provides tx_a11ytest_content: a custom heading-bearing table WITHOUT
        // the tt_content-specific child-type column.
        __DIR__ . '/../Fixtures/Extensions/a11y_test',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/HeadingViewHelperFixture.csv');
    }

    private function render(string $source, ?ServerRequestInterface $request = null, array $variables = []): string
    {
        $context = $this->get(RenderingContextFactory::class)->create([], $request);
        $context->getTemplatePaths()->setTemplateSource(
            '<html xmlns:mindfula11y="http://typo3.org/ns/MindfulMarkup/MindfulA11y/ViewHelpers" data-namespace-typo3-fluid="true">'
            . $source
            . '</html>'
        );

        $view = new TemplateView($context);
        $view->assignMultiple($variables);

        return trim($view->render());
    }

    private function structureAnalysisRequest(): ServerRequestInterface
    {
        $ticket = new StructureAnalysisTicket(
            requestId: str_repeat('ab', 16),
            pageId: 1,
            languageId: 0,
            workspaceId: 0,
            pageRecordSnapshot: str_repeat('a', 64),
            backendUserId: 1,
            backendOrigin: 'https://backend.example',
            frontendOrigin: 'https://frontend.example',
            target: '/',
            expiresAt: PHP_INT_MAX,
        );

        return (new ServerRequest('https://frontend.example/'))
            ->withAttribute(StructureAnalysisTicket::REQUEST_ATTRIBUTE, $ticket);
    }

    #[Test]
    public function descendantDerivesFromRenderedAncestor(): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="h2" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>'
        );

        self::assertStringContainsString('<h2>Parent</h2>', $output);
        self::assertStringContainsString('<h3>Child</h3>', $output);
    }

    #[Test]
    public function descendantUsesConfiguredChildTypeVerbatim(): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="h2" childType="h4" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>'
        );

        self::assertStringContainsString('<h2>Parent</h2>', $output);
        self::assertStringContainsString('<h4>Child</h4>', $output);
    }

    #[Test]
    public function descendantCanRenderAsH1ViaChildType(): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="h2" childType="h1" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>'
        );

        self::assertStringContainsString('<h1>Child</h1>', $output);
    }

    #[Test]
    public function descendantUsesNonHeadingChildTypesVerbatim(): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="h2" childType="p" relationId="paragraph">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="paragraph">Paragraph child</mindfula11y:heading.descendant>'
            . '<mindfula11y:heading type="h2" childType="div" relationId="division">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="division">Div child</mindfula11y:heading.descendant>'
        );

        self::assertStringContainsString('<p>Paragraph child</p>', $output);
        self::assertStringContainsString('<div>Div child</div>', $output);
    }

    #[Test]
    public function defaultEditorSelectorsOmitGenericDivButRenderingStillSupportsIt(): void
    {
        $editorValues = array_map(
            static fn(HeadingType $type): string => $type->value,
            array_filter(
                HeadingType::cases(),
                static fn(HeadingType $type): bool => $type !== HeadingType::DIV,
            ),
        );
        $headingItems = $GLOBALS['TCA']['tt_content']['columns']['tx_mindfula11y_headingtype']['config']['items'];
        $childItems = $GLOBALS['TCA']['tt_content']['columns']['tx_mindfula11y_childheadingtype']['config']['items'];

        self::assertSame($editorValues, array_column($headingItems, 'value'));
        self::assertSame(['', ...$editorValues], array_column($childItems, 'value'));
        self::assertSame(HeadingType::DIV, HeadingType::tryFrom('div'));

        $parameters = [
            'field' => 'tx_mindfula11y_headingtype',
            'row' => ['tx_mindfula11y_headingtype' => HeadingType::DIV->value],
            'items' => $headingItems,
        ];
        (new HeadingTypeItemsProcessor())->addStoredDivItem($parameters);
        self::assertSame(HeadingType::DIV->value, $parameters['items'][array_key_last($parameters['items'])]['value']);
    }

    #[Test]
    public function emptyHeadingRendersNothingButStillRegisters(): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="h3" relationId="a"></mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>'
        );

        self::assertStringNotContainsString('<h3>', $output);
        self::assertStringContainsString('<h4>Child</h4>', $output);
    }

    #[Test]
    public function renderTagFalseSuppressesOutputButStillRegisters(): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="h2" relationId="a" renderTag="false">Hidden headline</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>'
        );

        self::assertStringNotContainsString('Hidden headline', $output);
        self::assertStringContainsString('<h3>Child</h3>', $output);
    }

    #[Test]
    public function nestedDescendantsComposeViaRelationId(): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="h2" relationId="parent">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="parent" relationId="child">Child</mindfula11y:heading.descendant>'
            . '<mindfula11y:heading.descendant ancestorId="child">Grandchild</mindfula11y:heading.descendant>'
        );

        self::assertStringContainsString('<h3>Child</h3>', $output);
        self::assertStringContainsString('<h4>Grandchild</h4>', $output);
    }

    #[Test]
    public function childTypeWithDeeperLevelsContinuesFromChildType(): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="h2" childType="h3" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a" levels="2">Deep child</mindfula11y:heading.descendant>'
        );

        self::assertStringContainsString('<h4>Deep child</h4>', $output);
    }

    #[Test]
    public function siblingSharesAncestorOwnLevelNotChildType(): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="h2" childType="h5" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.sibling siblingId="a">Sibling</mindfula11y:heading.sibling>'
        );

        self::assertStringContainsString('<h2>Sibling</h2>', $output);
    }

    #[Test]
    public function nonHeadingAncestorKeepsDescendantNonHeading(): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="p" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>'
        );

        self::assertStringContainsString('<p>Child</p>', $output);
    }

    #[Test]
    public function integerRelationIdentifiersAreAccepted(): void
    {
        // Fluid v4 (TYPO3 13) passes integer variable values (e.g. {data.uid})
        // into string-typed arguments uncast; the ViewHelpers must cast at the
        // registry boundary instead of throwing a TypeError.
        $context = $this->get(RenderingContextFactory::class)->create();
        $context->getTemplatePaths()->setTemplateSource(
            '<html xmlns:mindfula11y="http://typo3.org/ns/MindfulMarkup/MindfulA11y/ViewHelpers" data-namespace-typo3-fluid="true">'
            . '<mindfula11y:heading type="h2" relationId="{uid}">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="{uid}">Child</mindfula11y:heading.descendant>'
            . '<mindfula11y:heading.sibling siblingId="{uid}">Sibling</mindfula11y:heading.sibling>'
            . '</html>'
        );
        $view = new TemplateView($context);
        $view->assign('uid', 42);

        $output = trim($view->render());

        self::assertStringContainsString('<h3>Child</h3>', $output);
        self::assertStringContainsString('<h2>Sibling</h2>', $output);
    }

    #[Test]
    public function integerTypeArgumentIsCastInsteadOfThrowing(): void
    {
        // Fluid 4 (TYPO3 13) passes an integer variable into the string-typed
        // `type` argument uncast, while Fluid 5 coerces it first — so the
        // arguments are set directly, as Fluid 4 hands them over, instead of
        // rendering a template. HeadingType::tryFrom() must not throw a
        // TypeError under strict_types; an integer is no valid type.
        $viewHelper = $this->get(HeadingViewHelper::class);
        $viewHelper->setRenderingContext($this->get(RenderingContextFactory::class)->create());
        $viewHelper->setArguments(['type' => 1]);

        $resolveHeadingType = new \ReflectionMethod($viewHelper, 'resolveHeadingType');

        self::assertNull($resolveHeadingType->invoke($viewHelper));
    }

    #[Test]
    public function numericStringRecordUidAndLevelsAreCastInsteadOfThrowing(): void
    {
        // Fluid 4 (TYPO3 13) hands a numeric string — a uid from TypoScript
        // settings or a FlexForm, say — into the int-typed arguments uncast;
        // set directly for the same reason as above.
        $context = $this->get(RenderingContextFactory::class)->create();
        $resolveHeadingType = new \ReflectionMethod(HeadingViewHelper::class, 'resolveHeadingType');

        $heading = $this->get(HeadingViewHelper::class);
        $heading->setRenderingContext($context);
        $heading->setArguments([
            'recordUid' => '999999',
            'recordTableName' => 'tt_content',
            'recordColumnName' => 'tx_mindfula11y_headingtype',
        ]);
        self::assertNull($resolveHeadingType->invoke($heading));

        $descendant = $this->get(DescendantViewHelper::class);
        $descendant->setRenderingContext($context);
        $descendant->setArguments(['levels' => '2']);
        $transformResolvedType = new \ReflectionMethod($descendant, 'transformResolvedType');
        self::assertSame(HeadingType::H4, $transformResolvedType->invoke($descendant, HeadingType::H2));
    }

    #[Test]
    public function unknownAncestorFallsBackToDefaultTag(): void
    {
        $output = $this->render(
            '<mindfula11y:heading.descendant ancestorId="never-registered">Child</mindfula11y:heading.descendant>'
        );

        self::assertStringContainsString('<h2>Child</h2>', $output);
    }

    /**
     * A request as TYPO3 hands it to Fluid while rendering a content element:
     * the element travels as the `currentContentObject` attribute — also inside
     * an uncached plugin on a cached page, where nothing else was rendered.
     */
    private function requestRenderingContentElement(int $uid, string $table = 'tt_content'): ServerRequestInterface
    {
        $row = BackendUtility::getRecord($table, $uid);
        self::assertIsArray($row);
        $request = new ServerRequest('https://frontend.example/');
        $contentObject = GeneralUtility::makeInstance(ContentObjectRenderer::class);
        $contentObject->setRequest($request);
        $contentObject->start($row, $table);

        return $request->withAttribute('currentContentObject', $contentObject);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function contentElementAncestorProvider(): array
    {
        return [
            'configured child type, verbatim' => [800, '', '<h4>Child</h4>'],
            'automatic: one level below the element' => [801, '', '<h4>Child</h4>'],
            'deeper levels continue from the child type' => [800, ' levels="2"', '<h5>Child</h5>'],
            // The element's own heading renders the default h2 then.
            'no stored type: below the default h2' => [803, '', '<h3>Child</h3>'],
            'an empty ancestorId counts as none' => [802, ' ancestorId=""', '<h5>Child</h5>'],
        ];
    }

    #[Test]
    #[DataProvider('contentElementAncestorProvider')]
    public function descendantWithoutAncestorDerivesFromTheContentElementBeingRendered(int $uid, string $arguments, string $expected): void
    {
        // What the element's own heading would have registered, read from the
        // row TYPO3 already loaded: no ids to wire, no rendering order, and the
        // same level whether or not the page came from the cache.
        $output = $this->render(
            '<mindfula11y:heading.descendant' . $arguments . '>Child</mindfula11y:heading.descendant>',
            $this->requestRenderingContentElement($uid),
        );

        self::assertSame($expected, $output);
    }

    #[Test]
    public function descendantWithoutAncestorKeepsTheDefaultTagOutsideAHeadingBearingRecord(): void
    {
        $markup = '<mindfula11y:heading.descendant>Child</mindfula11y:heading.descendant>';

        // The record's table does not define the heading-type column asked for.
        self::assertSame('<h2>Child</h2>', $this->render($markup, $this->requestRenderingContentElement(900, 'tx_a11ytest_content')));
        self::assertSame('<h2>Child</h2>', $this->render($markup));
    }

    #[Test]
    public function descendantWithoutAncestorReadsACustomTablesOwnHeadingColumn(): void
    {
        $output = $this->render(
            '<mindfula11y:heading.descendant recordColumnName="headingtype">Child</mindfula11y:heading.descendant>',
            $this->requestRenderingContentElement(900, 'tx_a11ytest_content'),
        );

        self::assertSame('<h4>Child</h4>', $output);
    }

    #[Test]
    public function recordArgumentsWinOverTheContentElementBeingRendered(): void
    {
        $output = $this->render(
            '<mindfula11y:heading.descendant recordUid="802">Child</mindfula11y:heading.descendant>',
            $this->requestRenderingContentElement(800),
        );

        self::assertSame('<h5>Child</h5>', $output);
    }

    #[Test]
    public function namedAncestorIsNotReplacedByTheContentElementBeingRendered(): void
    {
        // An ancestorId that does not resolve is a template mistake (wrong id
        // or rendering order); it must stay visible as the default tag.
        $output = $this->render(
            '<mindfula11y:heading.descendant ancestorId="never-registered">Child</mindfula11y:heading.descendant>',
            $this->requestRenderingContentElement(800),
        );

        self::assertSame('<h2>Child</h2>', $output);
    }

    #[Test]
    public function recordFallbackUsesTheRecordsChildTypeLikeARegisteredRelation(): void
    {
        // The registry is empty for an uncached plugin on a cached page; the
        // record arguments must then give the level the relation gave when the
        // whole page rendered, child type included.
        $output = $this->render(
            '<mindfula11y:heading.descendant ancestorId="not-rendered-in-this-pass" recordUid="800">Child</mindfula11y:heading.descendant>',
        );

        self::assertSame('<h4>Child</h4>', $output);
    }

    #[Test]
    public function recordFallbackOfARecordWithoutAStoredTypeMatchesTheRegisteredRelation(): void
    {
        // The element's own heading renders the default h2 and registers it,
        // so a descendant resolved through the registry is an h3. Resolved
        // through the record arguments instead — the uncached plugin on a
        // cached page — it must not flip to h2.
        $registered = $this->render(
            '<mindfula11y:heading relationId="element" recordUid="803">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="element" recordUid="803">Child</mindfula11y:heading.descendant>',
        );
        $fromRecord = $this->render(
            '<mindfula11y:heading.descendant ancestorId="not-rendered-in-this-pass-either" recordUid="803">Child</mindfula11y:heading.descendant>',
        );

        self::assertStringContainsString('<h3>Child</h3>', $registered);
        self::assertSame('<h3>Child</h3>', $fromRecord);
    }

    private function analysisRequestRenderingContentElement(int $uid, string $table = 'tt_content', array $rowOverrides = []): ServerRequestInterface
    {
        $request = $this->requestRenderingContentElement($uid, $table);
        $contentObject = $request->getAttribute('currentContentObject');
        $contentObject->data = array_replace($contentObject->data, $rowOverrides);

        return $request->withAttribute(
            StructureAnalysisTicket::REQUEST_ATTRIBUTE,
            $this->structureAnalysisRequest()->getAttribute(StructureAnalysisTicket::REQUEST_ATTRIBUTE),
        );
    }

    #[Test]
    public function descendantOfTheContentElementNamesThatElementAsItsAncestorForAnalysis(): void
    {
        // No relation id is known here; the module pairs the row with the
        // element's own heading through the record instead.
        $markup = '<mindfula11y:heading.descendant>Child</mindfula11y:heading.descendant>';

        self::assertSame(
            '<h4 data-mindfula11y-ancestor-table-name="tt_content" data-mindfula11y-ancestor-uid="800">Child</h4>',
            $this->render($markup, $this->analysisRequestRenderingContentElement(800)),
        );
        // A translated element's heading is annotated with the translation's uid.
        self::assertStringContainsString(
            'data-mindfula11y-ancestor-uid="801"',
            $this->render($markup, $this->analysisRequestRenderingContentElement(800, 'tt_content', ['_LOCALIZED_UID' => 801])),
        );
        // TYPO3 14's record rendering (`f:render.record`, `f:cObject data="{record}"`)
        // carries it among the computed properties instead.
        self::assertStringContainsString(
            'data-mindfula11y-ancestor-uid="801"',
            $this->render($markup, $this->analysisRequestRenderingContentElement(800, 'tt_content', ['_computed' => ['localizedUid' => 801]])),
        );
        self::assertSame(
            '<h2>Child</h2>',
            $this->render($markup, $this->analysisRequestRenderingContentElement(900, 'tx_a11ytest_content')),
            'a record without the heading-type column is no ancestor',
        );
    }

    #[Test]
    public function headingWithoutArgumentsIsTheHeadingOfTheContentElementBeingRendered(): void
    {
        $markup = '<mindfula11y:heading>Title</mindfula11y:heading>';

        self::assertSame('<h3>Title</h3>', $this->render($markup, $this->requestRenderingContentElement(801)));
        self::assertSame(
            '<h2>Title</h2>',
            $this->render($markup, $this->requestRenderingContentElement(803)),
            'an element without a stored type renders the default tag',
        );
        self::assertSame(
            '<h3>Title</h3>',
            $this->render(
                '<mindfula11y:heading recordColumnName="headingtype">Title</mindfula11y:heading>',
                $this->requestRenderingContentElement(900, 'tx_a11ytest_content'),
            ),
            'a custom table is read through its own heading column',
        );
        // Neither a record without the heading-type column nor a render
        // outside a content element is one.
        self::assertSame('<h2>Title</h2>', $this->render($markup, $this->requestRenderingContentElement(900, 'tx_a11ytest_content')));
        self::assertSame('<h2>Title</h2>', $this->render($markup));
    }

    #[Test]
    public function headingOfTheContentElementReadsTheRowAlreadyLoaded(): void
    {
        // The row TYPO3 rendered the element from is overlaid for workspace and
        // language; the stored values of the live row (h2, child type h4) must
        // not be read again.
        $request = $this->analysisRequestRenderingContentElement(800, 'tt_content', [
            'tx_mindfula11y_headingtype' => 'h5',
            'tx_mindfula11y_childheadingtype' => 'p',
        ]);

        $output = $this->render(
            '<mindfula11y:heading relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>',
            $request,
        );

        self::assertStringContainsString('<h5 ', $output);
        self::assertStringContainsString('data-mindfula11y-childtype-value="p"', $output);
        self::assertStringContainsString('>Child</p>', $output);
    }

    #[Test]
    public function headingOfTheContentElementIsAnnotatedWithThatElementForAnalysis(): void
    {
        $markup = '<mindfula11y:heading>Title</mindfula11y:heading>';

        self::assertSame(
            '<h2 data-mindfula11y-record-table-name="tt_content" data-mindfula11y-record-column-name="tx_mindfula11y_headingtype" data-mindfula11y-record-uid="800">Title</h2>',
            $this->render($markup, $this->analysisRequestRenderingContentElement(800)),
        );
        // Editing a translated element must target the translation.
        self::assertStringContainsString(
            'data-mindfula11y-record-uid="801"',
            $this->render($markup, $this->analysisRequestRenderingContentElement(800, 'tt_content', ['_LOCALIZED_UID' => 801])),
        );
        self::assertStringContainsString(
            'data-mindfula11y-record-uid="801"',
            $this->render($markup, $this->analysisRequestRenderingContentElement(800, 'tt_content', ['_computed' => ['localizedUid' => 801]])),
        );
        self::assertSame(
            '<h2>Title</h2>',
            $this->render($markup, $this->analysisRequestRenderingContentElement(900, 'tx_a11ytest_content')),
            'a record without the heading-type column is not annotated',
        );
    }

    #[Test]
    public function containerHeadingOfTheContentElementPublishesThatElementsChildType(): void
    {
        $output = $this->render(
            '<mindfula11y:heading relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>',
            $this->analysisRequestRenderingContentElement(800),
        );

        $parentMarkup = substr($output, 0, (int)strpos($output, '<h4'));
        self::assertStringContainsString('data-mindfula11y-childtype-uid="800"', $parentMarkup);
        self::assertStringContainsString('data-mindfula11y-childtype-value="h4"', $parentMarkup);
        self::assertStringContainsString('>Child</h4>', $output);
    }

    #[Test]
    public function suppressedHeadingOfTheContentElementKeepsItsRecordOnTheMarker(): void
    {
        $output = $this->render(
            '<mindfula11y:heading relationId="a" renderTag="false">Hidden</mindfula11y:heading>',
            $this->analysisRequestRenderingContentElement(801),
        );

        self::assertStringContainsString('data-mindfula11y-container="h3"', $output);
        self::assertStringContainsString('data-mindfula11y-record-uid="801"', $output);
    }

    #[Test]
    public function headingWithAnExplicitTypeStaysStaticInsideAContentElement(): void
    {
        // A fixed inner heading must not become a second editable row for the
        // element's heading type.
        self::assertSame(
            '<h4>Fixed</h4>',
            $this->render(
                '<mindfula11y:heading type="h4">Fixed</mindfula11y:heading>',
                $this->analysisRequestRenderingContentElement(800),
            ),
        );
    }

    #[Test]
    public function headingRecordArgumentsWinOverTheContentElementBeingRendered(): void
    {
        $output = $this->render(
            '<mindfula11y:heading recordUid="802">Other</mindfula11y:heading>',
            $this->analysisRequestRenderingContentElement(800),
        );

        self::assertStringStartsWith('<h4 ', $output);
        self::assertStringContainsString('data-mindfula11y-record-uid="802"', $output);
    }

    #[Test]
    public function descendantOfANamedRecordNamesThatRecordAsItsAncestorForAnalysis(): void
    {
        $output = $this->render(
            '<mindfula11y:heading.descendant recordUid="802">Child</mindfula11y:heading.descendant>',
            $this->analysisRequestRenderingContentElement(800),
        );

        self::assertSame(
            '<h5 data-mindfula11y-ancestor-table-name="tt_content" data-mindfula11y-ancestor-uid="802">Child</h5>',
            $output,
        );
    }

    #[Test]
    public function descendantOfANamedAncestorEmitsNoAncestorRecordForAnalysis(): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="h2" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a" recordUid="802">Child</mindfula11y:heading.descendant>',
            $this->analysisRequestRenderingContentElement(800),
        );

        self::assertStringContainsString('<h3 data-mindfula11y-ancestor-id="a">Child</h3>', $output);
    }

    #[Test]
    public function childTypeResolvesFromRecordColumn(): void
    {
        $output = $this->render(
            '<mindfula11y:heading recordUid="800" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>'
        );

        self::assertStringContainsString('<h2>Parent</h2>', $output);
        self::assertStringContainsString('<h4>Child</h4>', $output);
    }

    #[Test]
    public function emptyChildTypeArgumentMeansAutomaticWithoutRecordFallback(): void
    {
        // childType="" (e.g. an empty template field) must NOT fall through to the
        // record's child-type column (which holds h4 for uid 800).
        $output = $this->render(
            '<mindfula11y:heading type="h2" childType="" recordUid="800" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>'
        );

        self::assertStringContainsString('<h3>Child</h3>', $output);
    }

    #[Test]
    public function customTableWithoutChildTypeColumnSkipsRecordFallback(): void
    {
        // A pre-existing custom-table integration only configures its own
        // heading column. The implicit child-type fallback must not SELECT the
        // default tx_mindfula11y_childheadingtype column on such a table — that
        // column does not exist there and the query would abort rendering.
        $output = $this->render(
            '<mindfula11y:heading recordUid="900" recordTableName="tx_a11ytest_content" recordColumnName="headingtype" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>'
        );

        self::assertStringContainsString('<h3>Parent</h3>', $output);
        self::assertStringContainsString('<h4>Child</h4>', $output);
    }

    #[Test]
    public function customTableDescendantEmitsNoChildTypeCoordinatesForAnalysis(): void
    {
        // Without a child-type column on the table there is nothing the module
        // could edit, so no record coordinates may be emitted for the derived row.
        $output = $this->render(
            '<mindfula11y:heading recordUid="900" recordTableName="tx_a11ytest_content" recordColumnName="headingtype" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>',
            $this->structureAnalysisRequest(),
        );

        $childMarkup = substr($output, (int)strpos($output, '<h4'));
        self::assertStringContainsString('data-mindfula11y-ancestor-id="a"', $childMarkup);
        self::assertStringNotContainsString('data-mindfula11y-record-uid', $childMarkup);
    }

    #[Test]
    public function derivedHeadingEmitsOnlyRelationCoordinatesForAnalysis(): void
    {
        // The container row owns the child-type select now: derived rows carry the
        // ancestor reference for the jump affordance and nothing editable.
        $output = $this->render(
            '<mindfula11y:heading recordUid="800" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a" relationId="child">Child</mindfula11y:heading.descendant>',
            $this->structureAnalysisRequest(),
        );

        $childMarkup = substr($output, (int)strpos($output, '<h4'));
        self::assertStringContainsString('data-mindfula11y-ancestor-id="a"', $childMarkup);
        self::assertStringContainsString('data-mindfula11y-relation-id="child"', $childMarkup);
        self::assertStringNotContainsString('data-mindfula11y-record-', $childMarkup);
    }

    #[Test]
    public function descendantWithoutAncestorRecordEmitsNoRecordCoordinates(): void
    {
        // The ancestor registered no record coordinates (template-only relation):
        // nothing is editable, so no coordinates may be emitted.
        $output = $this->render(
            '<mindfula11y:heading type="h2" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>',
            $this->structureAnalysisRequest(),
        );

        $childMarkup = substr($output, (int)strpos($output, '<h3'));
        self::assertStringContainsString('data-mindfula11y-ancestor-id="a"', $childMarkup);
        self::assertStringNotContainsString('data-mindfula11y-record-uid', $childMarkup);
    }

    #[Test]
    public function descendantWithDeeperLevelsEmitsNoRecordCoordinates(): void
    {
        // Derived rows never carry record coordinates; levels > 1 additionally
        // detaches the rendered level from the stored value.
        $output = $this->render(
            '<mindfula11y:heading recordUid="800" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a" levels="2">Child</mindfula11y:heading.descendant>',
            $this->structureAnalysisRequest(),
        );

        $childMarkup = substr($output, (int)strpos($output, '<h5'));
        self::assertStringContainsString('data-mindfula11y-ancestor-id="a"', $childMarkup);
        self::assertStringNotContainsString('data-mindfula11y-record-uid', $childMarkup);
    }

    #[Test]
    public function containerHeadingEmitsChildTypeCoordinatesOnItsOwnTag(): void
    {
        $output = $this->render(
            '<mindfula11y:heading recordUid="800" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>',
            $this->structureAnalysisRequest(),
        );

        $parentMarkup = substr($output, 0, (int)strpos($output, '<h4'));
        self::assertStringContainsString('data-mindfula11y-childtype-table-name="tt_content"', $parentMarkup);
        self::assertStringContainsString('data-mindfula11y-childtype-column-name="tx_mindfula11y_childheadingtype"', $parentMarkup);
        self::assertStringContainsString('data-mindfula11y-childtype-uid="800"', $parentMarkup);
        self::assertStringContainsString('data-mindfula11y-childtype-value="h4"', $parentMarkup);
    }

    #[Test]
    public function automaticContainerEmitsEmptyChildTypeValue(): void
    {
        // Record 801 stores no child type: the column is still the editable target,
        // with '' ("automatic") as the stored value.
        $output = $this->render(
            '<mindfula11y:heading recordUid="801" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>',
            $this->structureAnalysisRequest(),
        );

        $parentMarkup = substr($output, 0, (int)strpos($output, '<h4'));
        self::assertStringContainsString('data-mindfula11y-childtype-uid="801"', $parentMarkup);
        self::assertStringContainsString('data-mindfula11y-childtype-value=""', $parentMarkup);
    }

    #[Test]
    public function headingWithoutRelationIdEmitsNoChildTypeCoordinates(): void
    {
        // Nothing can reference this heading, so its child-type column is irrelevant.
        $output = $this->render(
            '<mindfula11y:heading recordUid="800">Parent</mindfula11y:heading>',
            $this->structureAnalysisRequest(),
        );

        self::assertStringNotContainsString('data-mindfula11y-childtype-', $output);
    }

    #[Test]
    public function customTableContainerEmitsNoChildTypeCoordinates(): void
    {
        // tx_a11ytest_content has no child-type column in TCA: no coordinates,
        // and (Global Constraints) no SELECT of the nonexistent column either.
        $output = $this->render(
            '<mindfula11y:heading recordUid="900" recordTableName="tx_a11ytest_content" recordColumnName="headingtype" relationId="a">Parent</mindfula11y:heading>',
            $this->structureAnalysisRequest(),
        );

        self::assertStringNotContainsString('data-mindfula11y-childtype-', $output);
    }

    #[Test]
    public function suppressedContainerEmitsHiddenMarkerForAnalysis(): void
    {
        // Record 800: own type h2 (headingtype column), child type h4. An empty
        // heading renders nothing, but the analysis request needs a container row:
        // jump target for descendants, and the editable child-type column's home.
        $output = $this->render(
            '<mindfula11y:heading recordUid="800" relationId="a"></mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>',
            $this->structureAnalysisRequest(),
        );

        self::assertStringContainsString('data-mindfula11y-container="h2"', $output);
        self::assertStringContainsString('hidden', $output);
        self::assertStringContainsString('data-mindfula11y-relation-id="a"', $output);
        self::assertStringContainsString('data-mindfula11y-record-uid="800"', $output);
        self::assertStringContainsString('data-mindfula11y-record-value="h2"', $output);
        self::assertStringContainsString('data-mindfula11y-childtype-value="h4"', $output);
        self::assertStringContainsString('Child</h4>', $output);
    }

    #[Test]
    public function demotedHeadingEmitsDiscriminatorForAnalysis(): void
    {
        // A rendered p is invisible to the analyzer's h1-h6 collection: the
        // discriminator keeps the element's row (and its editable type) in the
        // module, and record-value tells the row which type is stored.
        $output = $this->render(
            '<mindfula11y:heading type="p" recordUid="800">Demoted</mindfula11y:heading>',
            $this->structureAnalysisRequest(),
        );

        self::assertStringContainsString('data-mindfula11y-demoted="p"', $output);
        self::assertStringContainsString('data-mindfula11y-record-uid="800"', $output);
        self::assertStringContainsString('data-mindfula11y-record-value="p"', $output);
        self::assertStringContainsString('>Demoted</p>', $output);
    }

    #[Test]
    public function renderedHeadingEmitsNoDemotedDiscriminator(): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="h2" recordUid="800">Heading</mindfula11y:heading>',
            $this->structureAnalysisRequest(),
        );

        self::assertStringNotContainsString('data-mindfula11y-demoted', $output);
        self::assertStringNotContainsString('data-mindfula11y-record-value', $output);
    }

    #[Test]
    public function unannotatedNonHeadingTagEmitsNoDiscriminator(): void
    {
        // Decorative template usage without record or relation coordinates has
        // nothing the module could show or edit: no row, no discriminator.
        $output = $this->render(
            '<mindfula11y:heading type="p">Plain</mindfula11y:heading>',
            $this->structureAnalysisRequest(),
        );

        self::assertStringNotContainsString('data-mindfula11y-', $output);
    }

    #[Test]
    public function demotedContainerKeepsRelationAndChildTypeCoordinatesForAnalysis(): void
    {
        // A container whose own header renders as a paragraph must keep its row:
        // it stays the descendants' jump target and the child-type column's home.
        // Record 801 stores no child type, so the descendant derives p verbatim
        // and carries the discriminator itself.
        $output = $this->render(
            '<mindfula11y:heading type="p" recordUid="801" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>',
            $this->structureAnalysisRequest(),
        );

        $parentMarkup = substr($output, 0, (int)strpos($output, 'Parent</p>'));
        self::assertStringContainsString('data-mindfula11y-demoted="p"', $parentMarkup);
        self::assertStringContainsString('data-mindfula11y-relation-id="a"', $parentMarkup);
        self::assertStringContainsString('data-mindfula11y-record-value="p"', $parentMarkup);
        self::assertStringContainsString('data-mindfula11y-childtype-uid="801"', $parentMarkup);
        self::assertStringContainsString('data-mindfula11y-childtype-value=""', $parentMarkup);

        $childMarkup = substr($output, (int)strpos($output, 'Parent</p>'));
        self::assertStringContainsString('data-mindfula11y-ancestor-id="a"', $childMarkup);
        self::assertStringContainsString('data-mindfula11y-demoted="p"', $childMarkup);
        self::assertStringContainsString('>Child</p>', $childMarkup);
    }

    #[Test]
    public function ticketlessFrontendRequestEmitsNoAnalysisAnnotations(): void
    {
        // The middleware-validated ticket attribute is the ONLY gate for the
        // analysis annotations. A regular frontend request (present, but
        // without the attribute) must produce clean public markup even when
        // record coordinates are configured — otherwise record uids, table
        // and column names would leak into every visitor-facing page. The
        // positive twin (containerHeadingEmitsChildTypeCoordinatesOnItsOwnTag)
        // proves the identical template DOES annotate under a ticket.
        $output = $this->render(
            '<mindfula11y:heading recordUid="800" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a" relationId="child">Child</mindfula11y:heading.descendant>'
            . '<mindfula11y:heading.sibling siblingId="a">Sibling</mindfula11y:heading.sibling>',
            new ServerRequest('https://frontend.example/'),
        );

        self::assertStringContainsString('<h2>Parent</h2>', $output);
        self::assertStringContainsString('<h4>Child</h4>', $output);
        self::assertStringContainsString('<h2>Sibling</h2>', $output);
        self::assertStringNotContainsString('data-mindfula11y-', $output);
    }

    #[Test]
    public function requestlessRenderingEmitsNoAnalysisAnnotations(): void
    {
        // Same guarantee when Fluid renders without any request in the
        // context (CLI/mail/widget rendering paths).
        $output = $this->render(
            '<mindfula11y:heading recordUid="800" relationId="a">Parent</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="a">Child</mindfula11y:heading.descendant>'
        );

        self::assertStringContainsString('<h2>Parent</h2>', $output);
        self::assertStringNotContainsString('data-mindfula11y-', $output);
    }

    #[Test]
    public function suppressedContainerRendersNothingOutsideAnalysis(): void
    {
        // Normal frontend output must stay byte-identical: no marker.
        $output = $this->render(
            '<mindfula11y:heading recordUid="800" relationId="a"></mindfula11y:heading>'
        );

        self::assertSame('', $output);
    }

    #[Test]
    public function suppressedHeadingWithoutRelationIdEmitsNoMarker(): void
    {
        // Nothing can reference it — a marker row would be pure noise.
        $output = $this->render(
            '<mindfula11y:heading recordUid="800"></mindfula11y:heading>',
            $this->structureAnalysisRequest(),
        );

        self::assertSame('', $output);
    }

    /**
     * Hostile values for the heading type, covering both shapes of the risk:
     * names that would break out of the tag, and names whose content model is
     * raw text (the browser decodes no entities inside them, so escaping the
     * children does not neutralize them).
     *
     * @return array<string, array{string}>
     */
    public static function hostileHeadingTypesProvider(): array
    {
        return [
            'script executes its children' => ['script'],
            'uppercase must not bypass the check' => ['SCRIPT'],
            'style injects CSS' => ['style'],
            'plaintext swallows the rest of the document' => ['plaintext'],
            'attribute smuggled after the element name' => ['h2 onload=alert(1)'],
            'element closed early' => ['h2><script>alert(1)</script'],
            'a plausible but non-existent level' => ['h7'],
            'a value from a different select' => ['presentation'],
        ];
    }

    #[Test]
    #[DataProvider('hostileHeadingTypesProvider')]
    public function hostileTypeArgumentFallsBackToTheDefaultTag(string $type): void
    {
        $output = $this->render(
            '<mindfula11y:heading type="{type}">C</mindfula11y:heading>',
            null,
            ['type' => $type],
        );

        self::assertSame('<h2>C</h2>', $output);
    }

    #[Test]
    #[DataProvider('hostileHeadingTypesProvider')]
    public function hostileStoredHeadingTypeFallsBackToTheDefaultTag(string $type): void
    {
        // Written straight into the column because that is reachable in practice:
        // DataHandler does NOT check a static-items select against its declared
        // items (see checkValueForGroupFolderSelect — the source itself notes the
        // missing check), so an editor can store any string here via tce_db, which
        // is the route the extension's own module save uses. Rendering is
        // therefore the only layer that sees every write path.
        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        $connection->insert('tt_content', [
            'uid' => 9001,
            'pid' => 1,
            'header' => 'probe',
            'tx_mindfula11y_headingtype' => $type,
        ]);

        $output = $this->render('<mindfula11y:heading recordUid="9001">C</mindfula11y:heading>');

        self::assertSame('<h2>C</h2>', $output);
    }

    #[Test]
    #[DataProvider('hostileHeadingTypesProvider')]
    public function hostileChildTypeFallsBackToAutomaticLevelling(string $type): void
    {
        $output = $this->render(
            '<mindfula11y:heading relationId="r" childType="{type}">P</mindfula11y:heading>'
            . '<mindfula11y:heading.descendant ancestorId="r">C</mindfula11y:heading.descendant>',
            null,
            ['type' => $type],
        );

        self::assertStringContainsString('<h2>P</h2>', $output);
        self::assertStringContainsString('<h3>C</h3>', $output);
    }
}
