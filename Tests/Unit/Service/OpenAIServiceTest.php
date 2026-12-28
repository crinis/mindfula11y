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

use MindfulMarkup\MindfulA11y\Service\ExtensionSettings;
use MindfulMarkup\MindfulA11y\Service\OpenAIService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * Failure diagnosability of the OpenAI client: a failed or unparseable
 * generation is a paid API call that silently produced nothing — it must
 * leave a log trail (the sibling ScanApiService models the same discipline).
 */
final class OpenAIServiceTest extends TestCase
{
    /** @param array<string, string> $configuration */
    private function openAIService(
        RequestFactory $requestFactory,
        LoggerInterface $logger,
        array $configuration = ['openAIApiKey' => 'sk-test'],
    ): OpenAIService {
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->with('mindfula11y')->willReturn($configuration);

        return new OpenAIService(new ExtensionSettings($extensionConfiguration), $requestFactory, $logger);
    }

    #[Test]
    public function missingExtensionConfigurationDisablesGenerationInsteadOfThrowing(): void
    {
        // Unsynced/legacy deployments have no extension configuration at all;
        // ExtensionConfiguration::get() then throws. The service must treat
        // that as "generation disabled" — isEnabledAndConfigured() is called
        // from FormEngine render paths where an exception breaks the form.
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willThrowException(
            new \TYPO3\CMS\Core\Configuration\Exception\ExtensionConfigurationExtensionNotConfiguredException(
                'not configured',
                1509654728,
            ),
        );
        $service = new OpenAIService(
            new ExtensionSettings($extensionConfiguration),
            $this->createMock(RequestFactory::class),
            $this->createMock(LoggerInterface::class),
        );

        self::assertFalse($service->isEnabledAndConfigured());
    }

    #[Test]
    public function failedApiRequestIsLoggedAndReturnsNull(): void
    {
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->method('request')->willThrowException(new \RuntimeException('connection refused'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        self::assertNull($this->openAIService($requestFactory, $logger)->respond('instructions', []));
    }

    #[Test]
    public function requestIsBoundedByATimeout(): void
    {
        // Core's HTTP.timeout default is 0 (wait forever): without an explicit
        // bound a stalled upstream hangs the editor's generation request.
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->expects(self::once())
            ->method('request')
            ->with(
                self::anything(),
                'POST',
                self::callback(static fn(array $options): bool => ($options['timeout'] ?? null) === 60
                    && ($options['connect_timeout'] ?? null) === 10),
            )
            ->willThrowException(new \RuntimeException('timed out'));

        self::assertNull($this->openAIService($requestFactory, $this->createMock(LoggerInterface::class))->respond('instructions', []));
    }

    #[Test]
    public function requestIsAPlainChatCompletionsCallToOpenAIByDefault(): void
    {
        // Chat Completions is the one request format every relevant provider
        // accepts. Only `model` and `messages` are sent: sampling and token
        // limit parameters are named and bounded differently per provider.
        $request = $this->captureRequest(['openAIApiKey' => 'sk-test'], 'instructions', [
            ['role' => 'user', 'content' => 'question'],
        ]);

        self::assertSame('https://api.openai.com/v1/chat/completions', $request['url']);
        self::assertSame('Bearer sk-test', $request['options']['headers']['Authorization'] ?? null);
        self::assertSame(
            [
                'model' => 'gpt-5.4-mini',
                'messages' => [
                    ['role' => 'system', 'content' => 'instructions'],
                    ['role' => 'user', 'content' => 'question'],
                ],
            ],
            json_decode((string)$request['options']['body'], true),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function apiUrlProvider(): array
    {
        return [
            'another provider' => ['https://api.mistral.ai/v1', 'https://api.mistral.ai/v1/chat/completions'],
            'trailing slash and whitespace' => [' http://localhost:11434/v1/ ', 'http://localhost:11434/v1/chat/completions'],
        ];
    }

    #[Test]
    #[DataProvider('apiUrlProvider')]
    public function configuredApiUrlSelectsTheService(string $apiUrl, string $expectedUrl): void
    {
        $request = $this->captureRequest(['openAIApiKey' => 'key', 'openAIApiUrl' => $apiUrl]);

        self::assertSame($expectedUrl, $request['url']);
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function blankApiUrlProvider(): array
    {
        return ['blank' => ['  '], 'null' => [null]];
    }

    #[Test]
    #[DataProvider('blankApiUrlProvider')]
    public function blankApiUrlDisablesGenerationInsteadOfFallingBackToOpenAI(?string $apiUrl): void
    {
        // A URL emptied by a deployment (an unset environment variable feeding
        // additional.php) means "another service, not reachable here" — images
        // and that service's key must not go to OpenAI instead.
        $configuration = ['openAIApiKey' => 'key', 'openAIApiUrl' => $apiUrl];

        self::assertFalse($this->openAIService(
            $this->createMock(RequestFactory::class),
            $this->createMock(LoggerInterface::class),
            $configuration,
        )->isEnabledAndConfigured());
        self::assertStringNotContainsString('api.openai.com', $this->captureRequest($configuration)['url']);
    }

    #[Test]
    public function blankModelDisablesGeneration(): void
    {
        // No service answers a request without a model: every click on
        // "Generate" would fail.
        self::assertFalse($this->openAIService(
            $this->createMock(RequestFactory::class),
            $this->createMock(LoggerInterface::class),
            ['openAIApiKey' => 'key', 'openAIChatModel' => '  '],
        )->isEnabledAndConfigured());
    }

    #[Test]
    public function redirectsAreNotFollowed(): void
    {
        // A 307/308 makes the HTTP client resend the request body, image
        // included, to whatever host the answer names. The image goes to the
        // configured URL and nowhere else.
        self::assertFalse($this->captureRequest(['openAIApiKey' => 'key'])['options']['allow_redirects'] ?? null);
    }

    #[Test]
    public function configuredModelIsSentAsEntered(): void
    {
        // Free text: providers name their models themselves, and a fixed
        // list goes stale with every model a provider retires.
        $request = $this->captureRequest(['openAIApiKey' => 'key', 'openAIChatModel' => ' claude-haiku-5-5 ']);

        self::assertSame('claude-haiku-5-5', json_decode((string)$request['options']['body'], true)['model'] ?? null);
    }

    #[Test]
    public function answerIsTheFirstChoicesMessageContent(): void
    {
        $service = $this->openAIService(
            $this->requestFactoryAnswering(['choices' => [['message' => ['role' => 'assistant', 'content' => 'A red door']]]]),
            $this->createMock(LoggerInterface::class),
        );

        self::assertSame('A red door', $service->respond('instructions', []));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function answerWithoutTextProvider(): array
    {
        return [
            'content is no string' => [['choices' => [['message' => ['content' => [['type' => 'text', 'text' => 'A red door']]]]]]],
            'no choices (an error object, a Responses API answer)' => [['error' => ['message' => 'model not found']]],
            'not JSON at all (a wrong API URL answering HTML)' => ['<html>Not found</html>'],
            'a bare JSON string' => ['"Not found"'],
        ];
    }

    #[Test]
    #[DataProvider('answerWithoutTextProvider')]
    public function answerWithoutTextIsLoggedAndReturnsNull(mixed $answer): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        self::assertNull($this->openAIService($this->requestFactoryAnswering($answer), $logger)->respond('instructions', []));
    }

    #[Test]
    public function unfollowedRedirectIsLoggedWithItsStatus(): void
    {
        // A redirect ends here (see redirectsAreNotFollowed()); the status is
        // what tells it apart from a service answering in another format.
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::anything(),
            self::callback(static fn(array $context): bool => ($context['status'] ?? null) === 307),
        );

        self::assertNull($this->openAIService($this->requestFactoryAnswering('', 307), $logger)->respond('instructions', []));
    }

    #[Test]
    public function blankAnswerReturnsNull(): void
    {
        $service = $this->openAIService(
            $this->requestFactoryAnswering(['choices' => [['message' => ['content' => " \n\t"]]]]),
            $this->createMock(LoggerInterface::class),
        );

        self::assertNull($service->respond('instructions', []));
    }

    private function requestFactoryAnswering(mixed $answer, int $status = 200): RequestFactory
    {
        $stream = $this->createMock(\Psr\Http\Message\StreamInterface::class);
        $stream->method('getContents')->willReturn(is_string($answer) ? $answer : json_encode($answer, JSON_THROW_ON_ERROR));
        $response = $this->createMock(\Psr\Http\Message\ResponseInterface::class);
        $response->method('getBody')->willReturn($stream);
        $response->method('getStatusCode')->willReturn($status);
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->method('request')->willReturn($response);

        return $requestFactory;
    }

    /**
     * @param array<string, string|null> $configuration
     * @param list<array<string, mixed>> $messages
     * @return array{url: string, options: array<string, mixed>}
     */
    private function captureRequest(array $configuration, string $instructions = 'instructions', array $messages = []): array
    {
        $captured = ['url' => '', 'options' => []];
        $requestFactory = $this->createMock(RequestFactory::class);
        $requestFactory->method('request')->willReturnCallback(
            static function (string $url, string $method, array $options) use (&$captured): never {
                $captured = ['url' => $url, 'options' => $options];
                throw new \RuntimeException('captured');
            },
        );

        $this->openAIService($requestFactory, $this->createMock(LoggerInterface::class), $configuration)
            ->respond($instructions, $messages);

        return $captured;
    }
}
