<?php

declare(strict_types=1);

/*
 * Mindful A11y extension for TYPO3 integrating accessibility tools into the backend.
 * Copyright (C) 2025  Mindful Markup, Felix Spittel
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 */

namespace MindfulMarkup\MindfulA11y\Service;

use TYPO3\CMS\Core\Http\RequestFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Client for the AI service that generates alternative texts: OpenAI by
 * default, or any service offering OpenAI's Chat Completions API under the
 * configured `openAIApiUrl` (Azure OpenAI, Gemini, Claude, Mistral, Ollama …).
 */
final readonly class OpenAIService
{
    private const DEFAULT_API_URL = 'https://api.openai.com/v1';

    private const DEFAULT_MODEL = 'gpt-5.4-mini';

    /**
     * Upper bound for one generation request (seconds). Core's HTTP.timeout
     * default is 0 — wait forever — so a stalled upstream would otherwise
     * hang the editor's request; image-input generations routinely take
     * tens of seconds, hence the generous bound.
     */
    private const REQUEST_TIMEOUT = 60;

    /** Upper bound for establishing the connection (seconds). */
    private const CONNECT_TIMEOUT = 10;

    public function __construct(
        private ExtensionSettings $extensionSettings,
        private RequestFactory $requestFactory,
        private LoggerInterface $logger,
    ) {}

    /**
     * Ask the model through the Chat Completions API (`/chat/completions`),
     * the one request format every relevant provider accepts.
     *
     * Only `model` and `messages` are sent: sampling and token-limit
     * parameters are named and bounded differently per provider, and a
     * value one accepts makes another reject the request.
     *
     * @param string $instructions The system instructions for the model.
     * @param list<array<string, mixed>> $messages Chat messages, each with `role` and `content`.
     *
     * @return string|null The generated text, or null if the request fails or answers without text.
     */
    public function respond(string $instructions, array $messages): ?string
    {
        $model = $this->getModelName();
        try {
            $options = [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->getApiKey(),
                    'Content-Type' => 'application/json',
                ],
                // THROW_ON_ERROR: an encode failure (e.g. malformed UTF-8 in
                // record-derived content) must fail cleanly instead of
                // sending a literal `false` as the request body.
                'body' => json_encode([
                    'model' => $model,
                    'messages' => [['role' => 'system', 'content' => $instructions], ...$messages],
                ], JSON_THROW_ON_ERROR),
                'timeout' => self::REQUEST_TIMEOUT,
                'connect_timeout' => self::CONNECT_TIMEOUT,
                // A 307/308 would resend the body, image included, to
                // whatever host the answer names. The image goes to the
                // configured URL and nowhere else.
                'allow_redirects' => false,
            ];
            /** @var ResponseInterface $response */
            $response = $this->requestFactory->request($this->getApiUrl() . '/chat/completions', 'POST', $options);
            $responseBody = $response->getBody()->getContents();
        } catch (\Exception $exception) {
            // A failed generation is a paid API call that produced nothing —
            // leave a trail so support cases are diagnosable.
            $this->logger->warning('Alternative text generation request failed', [
                'model' => $model,
                'exception' => $exception->getMessage(),
            ]);
            return null;
        }

        $content = json_decode($responseBody, true)['choices'][0]['message']['content'] ?? null;
        if (!is_string($content)) {
            // An error object, another API's answer, an HTML page from a
            // wrong API URL or a redirect, which is not followed: equally a
            // call that produced nothing.
            $this->logger->warning('Alternative text generation answered without text', [
                'model' => $model,
                'status' => $response->getStatusCode(),
                'type' => get_debug_type($content),
            ]);
            return null;
        }

        return preg_match('/\S/u', $content) === 1 ? $content : null;
    }

    /**
     * Base URL of the Chat Completions API, without the endpoint path.
     *
     * OpenAI only where the setting is missing (an installation configured
     * before it existed). A blank or null value stays blank and disables
     * generation: it must not redirect images meant for another service to
     * OpenAI.
     */
    private function getApiUrl(): string
    {
        return rtrim(trim((string)$this->extensionSettings->get('openAIApiUrl', self::DEFAULT_API_URL)), '/');
    }

    /**
     * The model ID as the configured service names it. Free text: providers
     * name their models themselves and retire them on their own schedule.
     */
    private function getModelName(): string
    {
        return trim((string)$this->extensionSettings->get('openAIChatModel', self::DEFAULT_MODEL));
    }

    /**
     * OpenAI's detail level for image input (low/high/auto).
     */
    public function getChatImageDetail(): string
    {
        return (string)$this->extensionSettings->get('openAIChatImageDetail', 'auto');
    }

    private function getApiKey(): string
    {
        return (string)$this->extensionSettings->get('openAIApiKey', '');
    }

    /**
     * Check if the file extension is supported for vision input.
     * 
     * @param string $extension
     * 
     * @return bool
     */
    public function isFileExtSupported(string $extension): bool
    {
        $supportedExtensions = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
        return in_array($extension, $supportedExtensions, true);
    }

    /**
     * Is alternative text generation enabled and configured.
     *
     * Checked both when generation controls are rendered and when a signed
     * demand is redeemed, so disabling the integration — by the switch or by
     * removing the key, the API URL or the model — takes effect for controls
     * already on screen.
     *
     * @return bool True if enabled and configured, false otherwise.
     */
    public function isEnabledAndConfigured(): bool
    {
        return !(bool)$this->extensionSettings->get('disableAltTextGeneration', false)
            && $this->getApiKey() !== ''
            && $this->getApiUrl() !== ''
            && $this->getModelName() !== '';
    }
}