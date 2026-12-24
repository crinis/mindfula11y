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

namespace MindfulMarkup\MindfulA11y\Tests\Unit\Service;

use MindfulMarkup\MindfulA11y\Service\AltTextGeneratorService;
use MindfulMarkup\MindfulA11y\Service\ExtensionSettings;
use MindfulMarkup\MindfulA11y\Service\OpenAIService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationExtensionNotConfiguredException;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Resource\FileInterface;

/**
 * Configuration robustness of the generation flow: a missing extension
 * configuration must fall back to the default image detail instead of
 * aborting the generation with an exception (the OpenAIService dependency
 * already guards its own reads the same way).
 */
final class AltTextGeneratorServiceTest extends TestCase
{
    #[Test]
    public function missingExtensionConfigurationFallsBackToTheDefaultImageDetail(): void
    {
        // Unsynced/legacy deployments have no extension configuration at all;
        // ExtensionConfiguration::get() then throws.
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willThrowException(
            new ExtensionConfigurationExtensionNotConfiguredException('not configured', 1509654728),
        );

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getContents')->willReturn(json_encode([
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'Generated alt']]],
        ], JSON_THROW_ON_ERROR));
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getBody')->willReturn($stream);

        $capturedOptions = null;
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->method('request')->willReturnCallback(
            function (string $url, string $method, array $options) use (&$capturedOptions, $response): ResponseInterface {
                $capturedOptions = $options;
                return $response;
            },
        );

        $file = $this->createMock(FileInterface::class);
        $file->method('getContents')->willReturn('image-bytes');
        $file->method('getMimeType')->willReturn('image/png');

        $service = new AltTextGeneratorService(
            new OpenAIService(new ExtensionSettings($extensionConfiguration), $requestFactory, $this->createMock(LoggerInterface::class)),
            $this->createMock(LoggerInterface::class),
        );

        self::assertSame('Generated alt', $service->generate($file)?->altText);
        // The default detail "auto" is left to the service: nothing is sent for it.
        self::assertSame(['url' => 'data:image/png;base64,' . base64_encode('image-bytes')], $this->imagePartOf($capturedOptions['body'] ?? '')['image_url'] ?? null);
    }

    #[Test]
    public function imageIsSentAsADataUrlTogetherWithAShortTextRequest(): void
    {
        // The portable Chat Completions image shape: an `image_url` part
        // holding a base64 data URL, next to a text part — the form every
        // provider's vision documentation uses.
        $capturedBody = null;
        $this->serviceAnswering('A red door', $capturedBody)->generate($this->imageFile());

        $messages = json_decode((string)$capturedBody, true)['messages'] ?? [];
        self::assertSame(['system', 'user'], array_column($messages, 'role'));
        self::assertSame(['image_url', 'text'], array_column($messages[1]['content'], 'type'));
        self::assertSame('data:image/png;base64,' . base64_encode('image-bytes'), $messages[1]['content'][0]['image_url']['url'] ?? null);
        self::assertNotSame('', trim((string)($messages[1]['content'][1]['text'] ?? '')));
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function imageDetailProvider(): array
    {
        return [
            'low' => ['low', 'low'],
            'high' => ['high', 'high'],
            // OpenAI's own default, and a parameter other services need not know.
            'auto is left to the service' => ['auto', null],
            'an unknown value is not passed on' => ['', null],
        ];
    }

    #[Test]
    #[DataProvider('imageDetailProvider')]
    public function onlyAChosenImageDetailIsSentWithTheImage(string $configuredDetail, ?string $sentDetail): void
    {
        $capturedBody = null;
        $this->serviceAnswering('A red door', $capturedBody, ['openAIChatImageDetail' => $configuredDetail])->generate($this->imageFile());

        self::assertSame($sentDetail, $this->imagePartOf($capturedBody)['image_url']['detail'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function imagePartOf(mixed $requestBody): array
    {
        return json_decode((string)$requestBody, true)['messages'][1]['content'][0] ?? [];
    }

    /**
     * The instructions ask the model to answer exactly "DECORATIVE" for a
     * purely decorative image. That verdict is no alternative text — stored
     * as one, screen readers would announce the word — so it must come back
     * as the decorative result, tolerating case and surrounding whitespace.
     *
     * @return array<string, array{string}>
     */
    public static function decorativeVerdictProvider(): array
    {
        return [
            'exact marker' => ['DECORATIVE'],
            'other case and whitespace' => ["  decorative\n"],
            'trailing period' => ['DECORATIVE.'],
            'quoted' => ['"decorative"'],
            'typographic quotes and period' => ['„DECORATIVE“.'],
        ];
    }

    #[Test]
    #[DataProvider('decorativeVerdictProvider')]
    public function decorativeVerdictIsReturnedAsDecorativeResultWithoutText(string $modelAnswer): void
    {
        $result = $this->serviceAnswering($modelAnswer)->generate($this->imageFile());

        self::assertNotNull($result);
        self::assertTrue($result->decorative);
        self::assertSame('', $result->altText);
    }

    #[Test]
    public function blankModelAnswerFailsGeneration(): void
    {
        self::assertNull($this->serviceAnswering(" \n\t\u{00a0}")->generate($this->imageFile()));
    }

    /**
     * Only the verdict on its own counts: a description mentioning the word
     * is a text, and is returned verbatim.
     *
     * @return array<string, array{string}>
     */
    public static function textMentioningTheMarkerProvider(): array
    {
        return [
            'leading word' => ['Decorative stucco ceiling of the town hall'],
            'trailing word' => ['Garland, purely decorative.'],
            'quoted inside a sentence' => ['Sign reading "DECORATIVE" above a shop door'],
        ];
    }

    #[Test]
    #[DataProvider('textMentioningTheMarkerProvider')]
    public function textContainingTheMarkerWordIsAnAlternativeText(string $modelAnswer): void
    {
        $result = $this->serviceAnswering($modelAnswer)->generate($this->imageFile());

        self::assertNotNull($result);
        self::assertFalse($result->decorative);
        self::assertSame($modelAnswer, $result->altText);
    }

    /**
     * The model answers in the site language, so the instructions must ask
     * for the untranslated marker on its own, and must not place a period
     * right after it (which models copy into their answer).
     */
    #[Test]
    public function instructionsAskForTheUntranslatedMarkerWithoutPunctuation(): void
    {
        $capturedBody = null;
        $service = $this->serviceAnswering('DECORATIVE', $capturedBody);

        $service->generate($this->imageFile(), 'de');

        $instructions = (string)(json_decode((string)$capturedBody, true)['messages'][0]['content'] ?? '');
        self::assertStringContainsString('DECORATIVE', $instructions);
        self::assertStringNotContainsString('DECORATIVE.', $instructions);
        self::assertStringContainsString('untranslated', $instructions);
    }

    /** @param array<string, string> $configuration */
    private function serviceAnswering(string $outputText, ?string &$capturedBody = null, array $configuration = []): AltTextGeneratorService
    {
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn($configuration);

        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getContents')->willReturn(json_encode([
            'choices' => [['message' => ['role' => 'assistant', 'content' => $outputText]]],
        ], JSON_THROW_ON_ERROR));
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getBody')->willReturn($stream);
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->method('request')->willReturnCallback(
            function (string $url, string $method, array $options) use (&$capturedBody, $response): ResponseInterface {
                $capturedBody = (string)($options['body'] ?? '');
                return $response;
            },
        );

        return new AltTextGeneratorService(
            new OpenAIService(new ExtensionSettings($extensionConfiguration), $requestFactory, $this->createMock(LoggerInterface::class)),
            $this->createMock(LoggerInterface::class),
        );
    }

    private function imageFile(): FileInterface
    {
        $file = $this->createMock(FileInterface::class);
        $file->method('getContents')->willReturn('image-bytes');
        $file->method('getMimeType')->willReturn('image/png');

        return $file;
    }

    /**
     * The image is read into memory and base64 inflates it by a further ~4/3,
     * so an oversized file must be rejected BEFORE getContents() runs — the
     * check exists to bound memory, and reading first would defeat it.
     */
    #[Test]
    public function oversizedImageIsRejectedWithoutReadingTheFile(): void
    {
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn([]);

        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->expects(self::never())->method('request');

        $file = $this->createMock(FileInterface::class);
        $file->method('getSize')->willReturn(21 * 1024 * 1024);
        $file->method('getIdentifier')->willReturn('/huge.png');
        $file->expects(self::never())->method('getContents');

        $service = new AltTextGeneratorService(
            new OpenAIService(new ExtensionSettings($extensionConfiguration), $requestFactory, $this->createMock(LoggerInterface::class)),
            $this->createMock(LoggerInterface::class),
        );

        self::assertNull($service->generate($file));
    }

    /**
     * getSize() is a file access, not a property read: core throws for a
     * deleted file and otherwise asks the storage driver whenever the size was
     * never indexed, which fails on an unreachable remote storage. The service
     * documents a null return for a failed generation, and the AJAX controller
     * turns exactly that into the localized error body — an escaping exception
     * would degrade it to an untyped 500.
     */
    #[Test]
    public function unreadableFileSizeFailsAsNullInsteadOfEscaping(): void
    {
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn([]);

        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->expects(self::never())->method('request');

        $file = $this->createMock(FileInterface::class);
        $file->method('getSize')->willThrowException(
            new \RuntimeException('File has been deleted.', 1329821480),
        );
        $file->method('getIdentifier')->willReturn('/gone.png');
        $file->expects(self::never())->method('getContents');

        // The editor only learns that generation failed, so the operator-facing
        // trace is the whole diagnosis for an unreachable storage.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::stringContains('could not be read'),
            self::callback(static fn(array $context): bool => ($context['file'] ?? null) === '/gone.png'),
        );

        $service = new AltTextGeneratorService(
            new OpenAIService(new ExtensionSettings($extensionConfiguration), $requestFactory, $this->createMock(LoggerInterface::class)),
            $logger,
        );

        self::assertNull($service->generate($file));
    }
}
