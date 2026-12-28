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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Fluid\Core\Rendering\RenderingContextFactory;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use TYPO3Fluid\Fluid\View\TemplateView;

/**
 * Renders the landmark ViewHelper through real Fluid to pin the element/role
 * mapping — in particular that banner and contentinfo carry an explicit role
 * attribute: header/footer only expose these landmark roles implicitly when
 * they are NOT descendants of sectioning content, and content elements
 * typically render inside main/section.
 */
final class LandmarkViewHelperTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['install'];

    protected array $testExtensionsToLoad = [
        'mindfulmarkup/mindfula11y',
    ];

    /**
     * @param array<string, mixed> $variables
     */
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
            languageId: 1,
            workspaceId: 0,
            pageRecordSnapshot: str_repeat('a', 64),
            backendUserId: 1,
            backendOrigin: 'https://backend.example',
            frontendOrigin: 'https://frontend.example',
            target: '/fr/',
            expiresAt: PHP_INT_MAX,
        );

        return (new ServerRequest('https://frontend.example/fr/'))
            ->withAttribute(StructureAnalysisTicket::REQUEST_ATTRIBUTE, $ticket);
    }

    #[Test]
    public function bannerRendersHeaderWithExplicitRole(): void
    {
        $output = $this->render('<mindfula11y:landmark role="banner">Header</mindfula11y:landmark>');

        self::assertStringContainsString('<header role="banner">Header</header>', $output);
    }

    #[Test]
    public function contentinfoRendersFooterWithExplicitRole(): void
    {
        $output = $this->render('<mindfula11y:landmark role="contentinfo">Footer</mindfula11y:landmark>');

        self::assertStringContainsString('<footer role="contentinfo">Footer</footer>', $output);
    }

    #[Test]
    public function navigationKeepsImplicitRole(): void
    {
        // nav maps to the navigation landmark regardless of nesting, so no
        // explicit role attribute must be emitted.
        $output = $this->render('<mindfula11y:landmark role="navigation">Links</mindfula11y:landmark>');

        self::assertStringContainsString('<nav>Links</nav>', $output);
    }

    #[Test]
    public function tagNameOverrideKeepsExplicitRole(): void
    {
        $output = $this->render('<mindfula11y:landmark role="navigation" tagName="div">Links</mindfula11y:landmark>');

        self::assertStringContainsString('<div role="navigation">Links</div>', $output);
    }

    #[Test]
    #[DataProvider('customElementNamesProvider')]
    public function tagNameOverrideRendersCustomElementNames(string $tagName): void
    {
        // The argument's contract includes integrators' own components — every
        // standards-valid custom element name must work, not only the ASCII-dash
        // convention: PCENChar also spans `.`, `_` and Unicode.
        $output = $this->render(
            '<mindfula11y:landmark tagName="{name}">Content</mindfula11y:landmark>',
            null,
            ['name' => $tagName],
        );

        self::assertStringContainsString('<' . $tagName . '>Content</' . $tagName . '>', $output);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function customElementNamesProvider(): array
    {
        return [
            'conventional dash name' => ['my-shell'],
            'period is a PCENChar' => ['my-widget.shell'],
            'underscore is a PCENChar' => ['my_widget-shell'],
            'non-ASCII letters are PCENChars' => ['my-élément'],
        ];
    }

    #[Test]
    public function tagNameIsUsedAsGiven(): void
    {
        // Pins the deliberate posture, so nobody re-adds an allowlist: `tagName`
        // is a template-author argument, used as written. `role` is the argument
        // that carries record data — see nonLandmarkRoleNeverReachesTheMarkup().
        $output = $this->render(
            '<mindfula11y:landmark tagName="{name}">Content</mindfula11y:landmark>',
            null,
            ['name' => 'aside'],
        );

        self::assertStringContainsString('<aside>Content</aside>', $output);
    }

    #[Test]
    public function genericOverrideWithoutARoleDropsTheAccessibleName(): void
    {
        // A generic container conveys no landmark, so keeping the accessible
        // name would label an element assistive technology cannot expose it on.
        $output = $this->render(
            '<mindfula11y:landmark tagName="span" aria="{label: \'Sidebar\'}">Content</mindfula11y:landmark>',
        );

        self::assertStringContainsString('<span>Content</span>', $output);
        self::assertStringNotContainsString('aria-label', $output);
    }

    #[Test]
    public function headerOverrideGetsAnExplicitBannerRole(): void
    {
        // header exposes banner ONLY at the top level; content elements render
        // inside main/section, so without an explicit role the element is
        // generic and the accessible name below would label nothing.
        $output = $this->render('<mindfula11y:landmark tagName="header" aria="{label: \'Article header\'}">C</mindfula11y:landmark>');

        self::assertStringContainsString('role="banner"', $output);
        self::assertStringContainsString('aria-label="Article header"', $output);
    }

    #[Test]
    public function footerOverrideGetsAnExplicitContentinfoRole(): void
    {
        $output = $this->render('<mindfula11y:landmark tagName="footer">C</mindfula11y:landmark>');

        self::assertStringContainsString('<footer role="contentinfo">C</footer>', $output);
    }

    #[Test]
    #[DataProvider('nonLandmarkRolesProvider')]
    public function nonLandmarkRoleNeverReachesTheMarkup(string $role): void
    {
        // The documented binding feeds this argument straight from a record
        // column, and DataHandler does NOT validate a static-items select
        // against its declared items (see checkValueForGroupFolderSelect: the
        // source itself notes the missing check), so an editor can store any
        // string there via tce_db. Rendering is therefore the only layer that
        // sees every write path — FormEngine, AJAX, CLI and imports alike.
        $output = $this->render(
            '<mindfula11y:landmark role="{role}">C</mindfula11y:landmark>',
            null,
            ['role' => $role],
        );

        self::assertStringContainsString('<div>C</div>', $output);
        self::assertStringNotContainsString('role=', $output);
    }

    #[Test]
    #[DataProvider('nonLandmarkRolesProvider')]
    public function nonLandmarkRoleIsDroppedEvenWithATagNameOverride(string $role): void
    {
        // The override branch must agree with the role-derived one: a stale
        // record value like "presentation" would otherwise reach the markup and
        // strip the element out of the accessibility tree, with the outcome
        // hinging on whether the template happened to pass tagName.
        $output = $this->render(
            '<mindfula11y:landmark role="{role}" tagName="div">C</mindfula11y:landmark>',
            null,
            ['role' => $role],
        );

        self::assertStringContainsString('<div>C</div>', $output);
        self::assertStringNotContainsString('role=', $output);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonLandmarkRolesProvider(): array
    {
        return [
            'presentation removes the element from the a11y tree' => ['presentation'],
            'none is its synonym' => ['none'],
            'an unknown value' => ['gibberish'],
        ];
    }

    #[Test]
    #[DataProvider('genericContainerProvider')]
    public function genericContainerOverridesRenderWithoutALandmarkRole(string $tagName): void
    {
        $output = $this->render(
            '<mindfula11y:landmark tagName="{name}">C</mindfula11y:landmark>',
            null,
            ['name' => $tagName],
        );

        self::assertStringContainsString('<' . $tagName . '>C</' . $tagName . '>', $output);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function genericContainerProvider(): array
    {
        return [
            'div' => ['div'],
            'span' => ['span'],
            'article' => ['article'],
        ];
    }

    #[Test]
    #[DataProvider('nonLandmarkOutcomeProvider')]
    public function ariaLabelIsDroppedWhenNoLandmarkSemanticsAreEmitted(string $source, array $variables): void
    {
        // The accessible name follows the RESOLVED outcome, not the raw
        // arguments: a generic element carries no landmark for the name to
        // attach to, so keeping it would only add noise to the a11y tree.
        $output = $this->render($source, null, $variables);

        self::assertStringNotContainsString('aria-label', $output);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function nonLandmarkOutcomeProvider(): array
    {
        return [
            'accepted but generic override, no role' => [
                '<mindfula11y:landmark tagName="div" aria="{label: \'Sidebar\'}">C</mindfula11y:landmark>',
                [],
            ],
            'accepted custom element, no role' => [
                '<mindfula11y:landmark tagName="my-shell" aria="{label: \'Sidebar\'}">C</mindfula11y:landmark>',
                [],
            ],
            'role that is not a landmark' => [
                '<mindfula11y:landmark role="{role}" aria="{label: \'Sidebar\'}">C</mindfula11y:landmark>',
                ['role' => 'gibberish'],
            ],
        ];
    }

    #[Test]
    #[DataProvider('landmarkOutcomeProvider')]
    public function ariaLabelSurvivesWhenLandmarkSemanticsAreEmitted(string $source): void
    {
        // The inverse guard: an element that IS a landmark keeps its accessible
        // name — including section/form, which only become landmarks by having one.
        $output = $this->render($source);

        self::assertStringContainsString('aria-label="Sidebar"', $output);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function landmarkOutcomeProvider(): array
    {
        return [
            'role-derived landmark element' => ['<mindfula11y:landmark role="navigation" aria="{label: \'Sidebar\'}">C</mindfula11y:landmark>'],
            'override carries the landmark implicitly' => ['<mindfula11y:landmark tagName="nav" aria="{label: \'Sidebar\'}">C</mindfula11y:landmark>'],
            'section is a landmark once named' => ['<mindfula11y:landmark tagName="section" aria="{label: \'Sidebar\'}">C</mindfula11y:landmark>'],
            'explicit role on a generic override' => ['<mindfula11y:landmark role="navigation" tagName="div" aria="{label: \'Sidebar\'}">C</mindfula11y:landmark>'],
        ];
    }

    #[Test]
    #[DataProvider('emptyContentTagNamesProvider')]
    public function emptyChildrenStillEmitAClosingTag(string $source, string $expected): void
    {
        // HTML has no self-closing syntax for these elements, so `<main />`
        // parses as an unclosed start tag and swallows every following sibling.
        $output = $this->render($source);

        self::assertStringContainsString($expected, $output);
        self::assertStringNotContainsString('/>', $output);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function emptyContentTagNamesProvider(): array
    {
        return [
            'role-derived element' => ['<mindfula11y:landmark role="main"></mindfula11y:landmark>', '<main></main>'],
            'custom element override' => ['<mindfula11y:landmark tagName="my-shell"></mindfula11y:landmark>', '<my-shell></my-shell>'],
        ];
    }

    #[Test]
    public function uppercaseCustomElementIsLowercasedInBothTags(): void
    {
        $output = $this->render(
            '<mindfula11y:landmark tagName="{name}">C</mindfula11y:landmark>',
            null,
            ['name' => 'MY-SHELL'],
        );

        self::assertStringContainsString('<my-shell>C</my-shell>', $output);
        self::assertStringNotContainsString('MY-SHELL', $output);
    }

    #[Test]
    public function ticketlessFrontendRequestEmitsNoAnalysisAnnotations(): void
    {
        // The ticket attribute is the sole gate for analysis annotations: a
        // regular frontend request must yield clean public markup even with
        // record coordinates configured, or record uids and column names
        // would leak to every visitor.
        $output = $this->render(
            '<mindfula11y:landmark role="navigation" recordUid="102">Links</mindfula11y:landmark>',
            new ServerRequest('https://frontend.example/'),
        );

        self::assertStringContainsString('<nav>Links</nav>', $output);
        self::assertStringNotContainsString('data-mindfula11y-', $output);
    }

    #[Test]
    public function structureAnalysisRequestAnnotatesProvidedRecordUid(): void
    {
        $output = $this->render(
            '<mindfula11y:landmark role="navigation" recordUid="102">Links</mindfula11y:landmark>',
            $this->structureAnalysisRequest(),
        );

        self::assertStringContainsString('data-mindfula11y-record-uid="102"', $output);
        self::assertStringNotContainsString('data-mindfula11y-record-uid="100"', $output);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function roleStatedForAnalysisProvider(): iterable
    {
        $record = 'data-mindfula11y-record-table-name="tt_content" data-mindfula11y-record-column-name="tx_mindfula11y_landmark" data-mindfula11y-record-uid="102"';

        // A section, form or nested aside conveys its role only with a name.
        yield 'region without a name' => ['role="region"', '<section ' . $record . ' data-mindfula11y-record-value="region">'];
        yield 'named region' => ['role="region" aria="{label: \'Offers\'}"', '<section aria-label="Offers" ' . $record . ' data-mindfula11y-record-value="region">'];
        yield 'form' => ['role="form"', '<form ' . $record . ' data-mindfula11y-record-value="form">'];
        yield 'complementary' => ['role="complementary"', '<aside ' . $record . ' data-mindfula11y-record-value="complementary">'];
        // A role attribute conveys the role whatever the element is.
        yield 'banner' => ['role="banner"', '<header role="banner" ' . $record . '>'];
        yield 'region on another element' => ['role="region" tagName="div"', '<div role="region" ' . $record . '>'];
        // No landmark was asked for.
        yield 'no landmark' => ['role=""', '<div ' . $record . '>'];
        yield 'no landmark on a section' => ['role="" tagName="section"', '<section ' . $record . '>'];
        yield 'unknown role' => ['role="presentation"', '<div ' . $record . '>'];
    }

    #[Test]
    #[DataProvider('roleStatedForAnalysisProvider')]
    public function analysisRequestStatesTheLandmarkRoleTheElementAloneHasToConvey(string $arguments, string $expectedTag): void
    {
        // Whether the element exposes that role is the analysis' call: it
        // lists a record's landmark that has no effect.
        $output = $this->render(
            '<mindfula11y:landmark ' . $arguments . ' recordUid="102">Body</mindfula11y:landmark>',
            $this->structureAnalysisRequest(),
        );

        self::assertStringStartsWith($expectedTag . 'Body', $output);
    }

    /**
     * A region the editor wants named by its heading, with a typed label as
     * well: the row TYPO3 renders the content element from.
     */
    private const ELEMENT = [
        'uid' => 100,
        'pid' => 1,
        'header' => 'Offers',
        'tx_mindfula11y_headingtype' => 'h2',
        'tx_mindfula11y_childheadingtype' => '',
        'tx_mindfula11y_landmark' => 'region',
        'tx_mindfula11y_arialabelledby' => 1,
        'tx_mindfula11y_arialabel' => 'Typed label',
    ];

    /**
     * A request as TYPO3 hands it to Fluid while rendering a content element:
     * the element travels as the `currentContentObject` attribute.
     *
     * @param array<string, mixed> $rowOverrides
     */
    private function requestRenderingContentElement(array $rowOverrides = [], bool $analysis = false): ServerRequestInterface
    {
        $request = $analysis ? $this->structureAnalysisRequest() : new ServerRequest('https://frontend.example/');
        $contentObject = GeneralUtility::makeInstance(ContentObjectRenderer::class);
        $contentObject->setRequest($request);
        $contentObject->start(array_replace(self::ELEMENT, $rowOverrides), 'tt_content');

        return $request->withAttribute('currentContentObject', $contentObject);
    }

    #[Test]
    public function landmarkWithoutArgumentsTakesRoleAndTypedLabelFromTheContentElement(): void
    {
        $output = $this->render(
            '<mindfula11y:landmark>Body</mindfula11y:landmark>',
            $this->requestRenderingContentElement(['tx_mindfula11y_arialabelledby' => 0]),
        );

        self::assertSame('<section aria-label="Typed label">Body</section>', $output);
    }

    #[Test]
    public function landmarkOfTheContentElementIsNamedByTheHeadingThatElementRendered(): void
    {
        $wrapping = $this->render(
            '<mindfula11y:landmark><mindfula11y:heading id="c100-heading">Offers</mindfula11y:heading>Body</mindfula11y:landmark>',
            $this->requestRenderingContentElement(),
        );
        // A frame whose content was rendered into a variable first.
        $captured = $this->render(
            '<f:variable name="content"><mindfula11y:heading id="c100-heading">Offers</mindfula11y:heading>Body</f:variable>'
            . '<mindfula11y:landmark>{content -> f:format.raw()}</mindfula11y:landmark>',
            $this->requestRenderingContentElement(),
        );

        $expected = '<section aria-labelledby="c100-heading"><h2 id="c100-heading">Offers</h2>Body</section>';
        self::assertSame($expected, $wrapping);
        self::assertSame($expected, $captured);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function noHeadingToNameTheLandmarkProvider(): array
    {
        return [
            'no heading at all' => ['Body'],
            'hidden heading' => ['<mindfula11y:heading id="c100-heading" renderTag="false">Offers</mindfula11y:heading>'],
            'whitespace-only heading' => ['<mindfula11y:heading id="c100-heading">  </mindfula11y:heading>'],
            'heading without an id' => ['<mindfula11y:heading>Offers</mindfula11y:heading>'],
            // A child element's heading, rendered inside a container's frame.
            'heading of another record' => ['<mindfula11y:heading recordUid="200" type="h3" id="c200-heading">Child</mindfula11y:heading>'],
            'heading inside the element that is not its own' => ['<mindfula11y:heading.descendant id="c100-item">Item</mindfula11y:heading.descendant>'],
            'fixed heading' => ['<mindfula11y:heading type="h3" id="c100-fixed">Fixed</mindfula11y:heading>'],
        ];
    }

    #[Test]
    #[DataProvider('noHeadingToNameTheLandmarkProvider')]
    public function landmarkFallsBackToTheTypedLabelWithoutARenderedHeadingOfItsElement(string $content): void
    {
        $output = $this->render(
            '<mindfula11y:landmark>' . $content . '</mindfula11y:landmark>',
            $this->requestRenderingContentElement(),
        );

        self::assertStringStartsWith('<section aria-label="Typed label">', $output);
        self::assertStringNotContainsString('aria-labelledby', $output);
    }

    #[Test]
    public function landmarkOfTheContentElementIsNamedByTheFirstHeadingItRendered(): void
    {
        // A plugin renders its element's header and then a heading per list
        // item, all for the plugin's own record.
        $output = $this->render(
            '<mindfula11y:landmark><mindfula11y:heading id="c100-heading">Offers</mindfula11y:heading>'
            . '<mindfula11y:heading id="c100-item-2">Item</mindfula11y:heading></mindfula11y:landmark>',
            $this->requestRenderingContentElement(),
        );

        self::assertStringStartsWith('<section aria-labelledby="c100-heading">', $output);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function labelFieldsOfAnElementWithoutARoleProvider(): array
    {
        return [
            'use heading as landmark name' => [['tx_mindfula11y_arialabelledby' => 1]],
            'custom landmark name' => [['tx_mindfula11y_arialabelledby' => 0]],
        ];
    }

    /**
     * The label fields keep what was entered before the editor chose "None".
     * On a section that name would make the element a region landmark.
     *
     * @param array<string, mixed> $labelFields
     */
    #[Test]
    #[DataProvider('labelFieldsOfAnElementWithoutARoleProvider')]
    public function elementWithoutARoleTakesNoNameFromItsLabelFields(array $labelFields): void
    {
        $output = $this->render(
            '<mindfula11y:landmark tagName="section"><mindfula11y:heading id="c100-heading">Offers</mindfula11y:heading>Body</mindfula11y:landmark>',
            $this->requestRenderingContentElement(['tx_mindfula11y_landmark' => ''] + $labelFields),
        );

        self::assertSame('<section><h2 id="c100-heading">Offers</h2>Body</section>', $output);
    }

    #[Test]
    public function landmarkOfTheContentElementWithoutAnyNameKeepsItsRole(): void
    {
        // Nothing is referenced that does not exist. An unnamed section is no
        // landmark in HTML, though: the landmark structure reports it.
        $output = $this->render(
            '<mindfula11y:landmark>Body</mindfula11y:landmark>',
            $this->requestRenderingContentElement(['tx_mindfula11y_arialabel' => '  ']),
        );

        self::assertSame('<section>Body</section>', $output);
    }

    #[Test]
    public function explicitLandmarkArgumentsWinOverTheContentElement(): void
    {
        $request = $this->requestRenderingContentElement();
        $heading = '<mindfula11y:heading id="c100-heading">Offers</mindfula11y:heading>';

        self::assertSame(
            '<div>Spacer</div>',
            $this->render('<mindfula11y:landmark role="">Spacer</mindfula11y:landmark>', $request),
            'an empty role is a choice: no landmark',
        );
        self::assertSame(
            '<nav>Links</nav>',
            $this->render('<mindfula11y:landmark role="navigation">Links</mindfula11y:landmark>', $request),
            'a role of the template names no record and takes no name from one',
        );
        self::assertSame(
            '<div>Body</div>',
            $this->render('<mindfula11y:landmark recordUid="100">Body</mindfula11y:landmark>', $request),
            'a named record keeps passing its role',
        );
        self::assertStringStartsWith(
            '<section aria-label="Given">',
            $this->render('<mindfula11y:landmark aria="{label: \'Given\'}">' . $heading . '</mindfula11y:landmark>', $request),
        );
        self::assertStringStartsWith(
            '<aside role="region" aria-labelledby="c100-heading">',
            $this->render('<mindfula11y:landmark tagName="aside">' . $heading . '</mindfula11y:landmark>', $request),
        );
    }

    /**
     * A container's child renders its own heading as a descendant of the
     * container's, which names no landmark. Its template passes that heading
     * as the name where the editor chose it, and an empty value otherwise.
     */
    #[Test]
    public function emptyNameGivenInTheTemplateLeavesTheNameToTheElement(): void
    {
        $markup = '<f:variable name="headingId" value="{f:if(condition: data.tx_mindfula11y_arialabelledby, then: \'c{data.uid}-heading\')}" />'
            . '<mindfula11y:landmark aria="{labelledby: headingId}">'
            . '<mindfula11y:heading.descendant ancestorId="container" id="c{data.uid}-heading">{data.header}</mindfula11y:heading.descendant>'
            . '</mindfula11y:landmark>';

        self::assertStringStartsWith(
            '<section aria-labelledby="c100-heading"><',
            $this->render($markup, $this->requestRenderingContentElement(), ['data' => self::ELEMENT]),
        );
        self::assertStringStartsWith(
            '<section aria-label="Typed label"><',
            $this->render(
                $markup,
                $this->requestRenderingContentElement(['tx_mindfula11y_arialabelledby' => 0]),
                ['data' => ['tx_mindfula11y_arialabelledby' => 0] + self::ELEMENT],
            ),
        );
        // The condition yields null on Fluid 5 and an empty string on Fluid 4.
        self::assertSame(
            '<section aria-label="Typed label">Body</section>',
            $this->render(
                '<mindfula11y:landmark aria="{labelledby: \'\'}">Body</mindfula11y:landmark>',
                $this->requestRenderingContentElement(['tx_mindfula11y_arialabelledby' => 0]),
            ),
        );
    }

    #[Test]
    public function roleBoundToAConditionDerivesOnlyWhileTheConditionHolds(): void
    {
        // A frame template switches the landmark off for an element without
        // content (a spacer) and leaves the role to the element otherwise.
        $markup = '<mindfula11y:landmark role="{f:if(condition: content, else: \'\')}">{content}</mindfula11y:landmark>';
        $request = $this->requestRenderingContentElement(['tx_mindfula11y_arialabelledby' => 0]);

        self::assertSame('<section aria-label="Typed label">Body</section>', $this->render($markup, $request, ['content' => 'Body']));
        self::assertSame('<div></div>', $this->render($markup, $request, ['content' => '']));
    }

    #[Test]
    public function landmarkOutsideARoleBearingContentElementStaysAPlainContainer(): void
    {
        $markup = '<mindfula11y:landmark>Body</mindfula11y:landmark>';
        $request = new ServerRequest('https://frontend.example/');
        $contentObject = GeneralUtility::makeInstance(ContentObjectRenderer::class);
        $contentObject->setRequest($request);
        // A page's row has no landmark column.
        $contentObject->start(['uid' => 1, 'title' => 'Page'], 'pages');

        self::assertSame('<div>Body</div>', $this->render($markup));
        self::assertSame('<div>Body</div>', $this->render($markup, $request->withAttribute('currentContentObject', $contentObject)));
        self::assertSame(
            '<div>Body</div>',
            $this->render($markup, $this->requestRenderingContentElement(['tx_mindfula11y_landmark' => ''])),
            'an element without a role is no landmark, whatever its label fields say',
        );
    }

    #[Test]
    public function landmarkOfTheContentElementIsAnnotatedWithThatElementForAnalysis(): void
    {
        $markup = '<mindfula11y:landmark><mindfula11y:heading id="c100-heading">Offers</mindfula11y:heading></mindfula11y:landmark>';

        $output = $this->render($markup, $this->requestRenderingContentElement([], true));
        self::assertStringStartsWith(
            '<section aria-labelledby="c100-heading" data-mindfula11y-record-table-name="tt_content" data-mindfula11y-record-column-name="tx_mindfula11y_landmark" data-mindfula11y-record-uid="100" data-mindfula11y-record-value="region">',
            $output,
        );

        // A translated element: landmark and heading both count by the
        // translation's uid, so editing targets it and the two still pair.
        foreach ([['_LOCALIZED_UID' => 101], ['_computed' => ['localizedUid' => 101]]] as $translation) {
            $output = $this->render($markup, $this->requestRenderingContentElement($translation, true));
            self::assertStringStartsWith('<section aria-labelledby="c100-heading" ', $output);
            self::assertStringContainsString('data-mindfula11y-record-column-name="tx_mindfula11y_landmark" data-mindfula11y-record-uid="101"', $output);
        }
    }
}
