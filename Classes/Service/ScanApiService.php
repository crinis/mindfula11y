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

use MindfulMarkup\MindfulA11y\Enum\ScanMode;
use MindfulMarkup\MindfulA11y\Exception\ScanApiRequestException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * Class ScanApiService.
 *
 * This class handles communication with the external accessibility scanner
 * API (mindfulapi >= 0.7, versioned route prefix /v1, errors as RFC 9457
 * application/problem+json).
 */
final readonly class ScanApiService
{
    /**
     * Timeout for HTTP requests to the external scanner API (seconds).
     */
    private const REQUEST_TIMEOUT = 10;

    /** Upper bound on scanner-supplied text forwarded to a backend user. */
    private const MAX_CLIENT_DETAIL_LENGTH = 1000;

    /** Upper bound on one field error ("pointer: message") within that text. */
    private const MAX_CLIENT_FIELD_ERROR_LENGTH = 400;

    /**
     * Versioned route prefix of all business endpoints (the health endpoint is unprefixed).
     */
    private const API_VERSION_PREFIX = '/v1';

    /**
     * Most URLs MindfulAPI accepts in one url_list scan (its MAX_URL_LIST_ITEMS);
     * a longer list is rejected with a validation error.
     */
    public const MAX_URL_LIST_URLS = 500;

    /**
     * Constructor.
     *
     * @param ExtensionSettings $extensionSettings The extension settings.
     * @param RequestFactory $requestFactory The HTTP request factory.
     * @param LoggerInterface $logger The logger instance.
     */
    public function __construct(
        private ExtensionSettings $extensionSettings,
        private RequestFactory $requestFactory,
        private LoggerInterface $logger,
    ) {}

    /**
     * Get the API URL from extension configuration.
     *
     * @return string The API URL.
     */
    private function getApiUrl(): string
    {
        return rtrim((string)$this->extensionSettings->get('scannerApiUrl', ''), '/');
    }

    /**
     * Get the versioned base URL for business endpoints.
     */
    private function getApiBaseUrl(): string
    {
        return $this->getApiUrl() . self::API_VERSION_PREFIX;
    }

    /**
     * Get the API token from extension configuration.
     *
     * @return string The API token.
     */
    private function getApiToken(): string
    {
        return (string)$this->extensionSettings->get('scannerApiToken', '');
    }

    /**
     * Check if the scanner service is configured.
     * Only the API URL is required; the token is optional (the API supports open access).
     *
     * @return bool True if configured, false otherwise.
     */
    public function isConfigured(): bool
    {
        return !empty($this->getApiUrl());
    }

    /**
     * strtr() uses the longest match in a single pass, so overlapping
     * credentials cannot rewrite each other or the replacement marker.
     * Include the JSON wire spelling for diagnostics quoting the request body.
     *
     * @param array<mixed> $requestSecrets Credentials carried by this request.
     * @return array<int|string, string>
     */
    private function secretReplacements(array $requestSecrets): array
    {
        $replacements = [];
        foreach ([...array_values($requestSecrets), $this->getApiToken()] as $secret) {
            if (!is_string($secret) || $secret === '') {
                continue;
            }
            $replacements[$secret] = '[redacted]';
            $encoded = json_encode($secret);
            if ($encoded !== false) {
                $replacements[substr($encoded, 1, -1)] = '[redacted]';
            }
        }

        return $replacements;
    }

    /**
     * The problem details as they may be shown to a backend user.
     *
     * The scanner's own explanation is genuinely useful ("AI audit is not
     * enabled on this server."), so it is surfaced rather than replaced by a
     * generic message. For a validation failure the `detail` is only "One or
     * more fields failed validation." and the actionable text sits in
     * `errors[]` as `{pointer, message}` — appended as "pointer: message".
     * Every piece has already been redacted by parseProblemDetails(), and
     * the whole is length-bounded so an error page cannot become a channel for
     * bulk upstream output. Shortening cuts the middle: the scanner names what
     * failed first and the remedy last (blocked URLs, then how to allow them).
     *
     * @param list<array{pointer: string, message: string}> $errors
     */
    private function toClientSafeDetail(string $detail, array $errors): string
    {
        $parts = $detail !== '' ? [$detail] : [];
        foreach ($errors as ['pointer' => $pointer, 'message' => $message]) {
            $parts[] = $this->shortenInTheMiddle(
                $pointer !== '' ? $pointer . ': ' . $message : $message,
                self::MAX_CLIENT_FIELD_ERROR_LENGTH,
            );
        }

        return $this->shortenInTheMiddle(implode(' ', $parts), self::MAX_CLIENT_DETAIL_LENGTH);
    }

    /**
     * $text cut to at most $maxLength characters by replacing its middle with
     * an ellipsis, so that both its beginning and its end survive.
     */
    private function shortenInTheMiddle(string $text, int $maxLength): string
    {
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }
        $tailLength = intdiv($maxLength - 1, 2);

        return mb_substr($text, 0, $maxLength - 1 - $tailLength) . '…' . mb_substr($text, -$tailLength);
    }

    /**
     * Read only the documented upstream fields and redact them before any
     * caller can log them or pass them on in an exception.
     *
     * @param array<mixed> $requestSecrets
     * @return array{title: string, detail: string, errors: list<array{pointer: string, message: string}>}
     */
    private function parseProblemDetails(ResponseInterface $response, array $requestSecrets): array
    {
        $data = json_decode((string)$response->getBody(), true);
        $replacements = $this->secretReplacements($requestSecrets);
        $redact = static fn(mixed $value): string => is_string($value) ? strtr($value, $replacements) : '';
        $errors = [];
        foreach (is_array($data['errors'] ?? null) ? $data['errors'] : [] as $error) {
            $message = trim($redact($error['message'] ?? null));
            if ($message !== '') {
                $errors[] = ['pointer' => trim($redact($error['pointer'] ?? null)), 'message' => $message];
            }
        }

        return [
            'title' => $redact($data['title'] ?? null),
            'detail' => $redact($data['detail'] ?? null),
            'errors' => $errors,
        ];
    }

    /**
     * Send an authorized request to a versioned scanner API endpoint.
     *
     * Owns the transport concerns every endpoint shares: the configuration
     * guard, Accept/Authorization headers, timeout and error-suppression
     * defaults, and logging of network-level failures.
     *
     * @param array<string, mixed> $options Request options merged over the defaults; an explicit 'headers' entry wins per header name.
     * @param array<string, mixed> $logContext Context added to every log entry for this request.
     * @param array<mixed> $requestSecrets Credentials to redact from transport errors.
     * @return ResponseInterface|null Null when unconfigured (logged).
     * @throws ScanApiRequestException Unreachable (status 0) on a network-level failure (logged).
     */
    private function sendRequest(
        string $path,
        string $method,
        array $options,
        array $logContext,
        string $failureMessage,
        array $requestSecrets = [],
    ): ?ResponseInterface {
        if (!$this->isConfigured()) {
            $this->logger->error('Accessibility scanner API is not configured');
            return null;
        }

        $headers = ($options['headers'] ?? []) + ['Accept' => 'application/json'];
        $apiToken = $this->getApiToken();
        if (!empty($apiToken)) {
            $headers['Authorization'] = 'Bearer ' . $apiToken;
        }
        $options['headers'] = $headers;
        $options += [
            'timeout' => self::REQUEST_TIMEOUT,
            'http_errors' => false,
        ];

        try {
            return $this->requestFactory->request($this->getApiBaseUrl() . $path, $method, $options);
        } catch (\Exception $e) {
            $this->logger->error($failureMessage, ['exception' => strtr($e->getMessage(), $this->secretReplacements($requestSecrets))] + $logContext);
            throw new ScanApiRequestException(0);
        }
    }

    /**
     * Log an unexpected API response and surface it to the caller.
     *
     * Every path that answers a failed response with an exception goes through
     * here. The one path that does not throw stands apart deliberately:
     * getScan() degrades a non-200 to null so the module still renders.
     *
     * @param array<string, mixed> $logContext
     * @param array<int|string, mixed> $requestSecrets Credentials this request carried, redacted from the editor-facing detail.
     * @throws ScanApiRequestException Always.
     */
    private function throwProblem(
        ResponseInterface $response,
        string $message,
        array $logContext,
        string $level = 'error',
        array $requestSecrets = [],
    ): never {
        $problem = $this->logProblem($response, $message, $logContext, $level, $requestSecrets);

        throw new ScanApiRequestException(
            $response->getStatusCode(),
            $problem['title'],
            $this->toClientSafeDetail($problem['detail'], $problem['errors']),
            $this->parseRetryAfter($response),
        );
    }

    /**
     * The wait a response's Retry-After header asks for, in seconds: either
     * form RFC 9110 allows (delay-seconds or an HTTP date), null when absent
     * or unreadable.
     */
    private function parseRetryAfter(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaderLine('Retry-After'));
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return (int)$value;
        }
        // An HTTP date is always GMT; the format's "GMT" is literal text, so
        // the zone must be given or PHP's default timezone would apply. The
        // format is DATE_RFC7231 spelled out: PHP 8.5 deprecates the constant.
        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new \DateTimeZone('UTC'));

        return $date === false ? null : max(0, $date->getTimestamp() - time());
    }

    /**
     * Decode, log, and return the problem details of a failed response.
     *
     * @param array<string, mixed> $logContext
     * @param array<mixed> $requestSecrets Credentials this request carried, redacted from the log.
     * @return array{title: string, detail: string, errors: list<array{pointer: string, message: string}>}
     */
    private function logProblem(
        ResponseInterface $response,
        string $message,
        array $logContext,
        string $level = 'error',
        array $requestSecrets = [],
    ): array {
        $problem = $this->parseProblemDetails($response, $requestSecrets);
        $this->logger->log($level, $message, $logContext + [
            'status' => $response->getStatusCode(),
            'problemTitle' => $problem['title'],
            'problemDetail' => $problem['detail'],
            'problemErrors' => $problem['errors'],
        ]);

        return $problem;
    }

    /**
     * Decode a JSON response body.
     *
     * @param array<string, mixed> $logContext
     * @param array<mixed> $requestSecrets Credentials this request carried, redacted from the logged body.
     * @return array|null Null when the body is not a JSON object/array (logged).
     */
    private function decodeJsonBody(ResponseInterface $response, array $logContext, array $requestSecrets = []): ?array
    {
        $body = (string)$response->getBody();
        $data = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('Invalid JSON response from scan API', $logContext + [
                'json_error' => json_last_error_msg(),
                // Capped: a misbehaving endpoint may answer with a full HTML
                // error page that must not land in the log verbatim. Redacted
                // before capping, so a cut cannot split a secret past redaction.
                'body' => mb_substr(strtr($body, $this->secretReplacements($requestSecrets)), 0, 2048),
            ]);
            return null;
        }

        if (!is_array($data)) {
            // Valid JSON, but a scalar or null: nothing a caller can read.
            $this->logger->error('Unexpected JSON response type from scan API', $logContext + [
                'type' => get_debug_type($data),
            ]);
            return null;
        }

        return $data;
    }

    /**
     * Create a new scan for one or more URLs.
     *
     * @param string[] $urls The URLs to scan (for crawl mode: the start URL(s)).
     * @param bool $crawl Whether to use crawl mode.
     * @param array $crawlOptions Optional crawl options (e.g. globs, maxPages) passed through to the API.
     * @param array $scanOptions Optional scan options (e.g. basicAuth credentials) passed through to the API.
     * @param bool $includeAiAudit Whether MindfulAPI should run an AI audit.
     * @param string[]|null $aiAuditSkills Null omits the list (all server-enabled skills); an empty list selects no
     *   skill and therefore requests no AI audit at all (MindfulAPI rejects an empty list).
     * @return array|null The scan data or null on a decode failure.
     * @throws ScanApiRequestException When the API rejects the request (e.g. AI audit disabled server-side) or is unreachable.
     */
    public function createScan(
        array $urls,
        bool $crawl = false,
        array $crawlOptions = [],
        array $scanOptions = [],
        bool $includeAiAudit = false,
        ?array $aiAuditSkills = null,
    ): ?array {
        if (empty($urls)) {
            $this->logger->error('No URLs provided for scan');
            return null;
        }

        $urls = array_values($urls);
        $requestBody = match (ScanMode::forRequest($crawl, count($urls))) {
            ScanMode::Crawl => ['mode' => ScanMode::Crawl->value, 'startUrls' => $urls]
                + (empty($crawlOptions) ? [] : ['crawlOptions' => $crawlOptions]),
            ScanMode::SingleUrl => ['mode' => ScanMode::SingleUrl->value, 'url' => $urls[0]],
            ScanMode::UrlList => ['mode' => ScanMode::UrlList->value, 'urls' => $urls],
        };
        if (!empty($scanOptions)) {
            $requestBody['scanOptions'] = $scanOptions;
        }
        // An empty selection is no review: neither `"skills": []` (a 400) nor
        // `{}` (every server-enabled skill) may go out for it.
        if ($includeAiAudit && $aiAuditSkills !== []) {
            $requestBody['aiAudit'] = $aiAuditSkills === null
                ? new \stdClass()
                : ['skills' => array_values($aiAuditSkills)];
        }

        try {
            // THROW_ON_ERROR: an encode failure (e.g. malformed UTF-8 reaching
            // the pass-through options) must fail cleanly instead of sending a
            // literal `false` as the request body.
            $body = json_encode($requestBody, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $this->logger->error('Failed to encode scan request body', ['exception' => $e->getMessage()]);
            return null;
        }

        $requestSecrets = (array)($scanOptions['basicAuth'] ?? []);
        $response = $this->sendRequest(
            '/scans',
            'POST',
            [
                'headers' => ['Content-Type' => 'application/json'],
                'body' => $body,
            ],
            [],
            'Exception while creating scan',
            $requestSecrets,
        );
        if (null === $response) {
            return null;
        }

        if ($response->getStatusCode() !== 201) {
            // This request carried the site's Basic Auth credentials, so they
            // join the redaction set for the editor-facing message and the log.
            $this->throwProblem(
                $response,
                'Failed to create scan',
                [],
                requestSecrets: $requestSecrets,
            );
        }

        return $this->decodeJsonBody($response, [], $requestSecrets);
    }

    /**
     * Request cancellation of a running scan.
     *
     * @param string $scanId The scan ID.
     * @return array|null The updated scan data or null on a decode failure.
     * @throws ScanApiRequestException When the API rejects the request (409 = scan already terminal) or is unreachable.
     */
    public function cancelScan(string $scanId): ?array
    {
        $response = $this->sendRequest(
            '/scans/' . rawurlencode($scanId) . '/cancel',
            'POST',
            [],
            ['scanId' => $scanId],
            'Exception while canceling scan',
        );
        if (null === $response) {
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            $this->throwProblem($response, 'Failed to cancel scan', ['scanId' => $scanId], 'warning');
        }

        return $this->decodeJsonBody($response, ['scanId' => $scanId]);
    }

    /**
     * Fetch a pre-rendered HTML or PDF report for a completed scan.
     *
     * @param string $scanId The scan ID.
     * @param string $format Either 'html' or 'pdf'.
     * @return string|null Raw report body, or null when the API refuses the report.
     * @throws ScanApiRequestException When the API is unreachable.
     */
    public function getReport(string $scanId, string $format): ?string
    {
        $response = $this->sendRequest(
            '/scans/' . rawurlencode($scanId) . '/reports/' . $format,
            'GET',
            [
                'headers' => ['Accept' => $format === 'pdf' ? 'application/pdf' : 'text/html'],
                // Report rendering (PDF especially) may exceed the default API timeout.
                'timeout' => 30,
            ],
            ['scanId' => $scanId, 'format' => $format],
            'Exception while getting scan report',
        );
        if (null === $response) {
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            $this->logProblem($response, 'Failed to get scan report', ['scanId' => $scanId, 'format' => $format]);
            return null;
        }

        return (string)$response->getBody();
    }

    /**
     * Get scan for a given scan ID.
     *
     * @param string $scanId The scan ID.
     * @param string[] $pageUrls Optional page URL filter.
     * @return array|null The scan or null on a failed request or a decode failure.
     * @throws ScanApiRequestException With status 404 when the scanner no longer knows the
     *   scan (retention pruning) — a recoverable state distinct from a failed request —,
     *   with status 429 (carrying Retry-After) when the scanner rate-limits the request,
     *   and unreachable when it does not answer.
     */
    public function getScan(string $scanId, array $pageUrls = []): ?array
    {
        $path = '/scans/' . rawurlencode($scanId);
        if (!empty($pageUrls)) {
            $queryParts = [];
            foreach ($pageUrls as $pageUrl) {
                $queryParts[] = 'pageUrls=' . rawurlencode($pageUrl);
            }
            $path .= '?' . implode('&', $queryParts);
        }

        $response = $this->sendRequest($path, 'GET', [], ['scanId' => $scanId], 'Exception while getting scan results');
        if (null === $response) {
            return null;
        }

        // Handle 404 specifically - scan not found, should trigger new scan.
        // Thrown (not null) so the controller can answer 404 instead of the
        // generic 500 for failures — the client recovers by re-creating.
        if ($response->getStatusCode() === 404) {
            $this->throwProblem($response, 'Scan not found, will trigger new scan', ['scanId' => $scanId], 'info');
        }

        // MindfulAPI throttles per client IP, and every editor of this
        // installation shares it. Thrown (not null) so the controller can pass
        // the limit and its Retry-After on instead of the generic failure,
        // which the scan view would keep re-polling into.
        if ($response->getStatusCode() === 429) {
            $this->throwProblem($response, 'Scanner API rate limit reached while getting scan results', ['scanId' => $scanId], 'warning');
        }

        if ($response->getStatusCode() !== 200) {
            $this->logProblem($response, 'Failed to get scan results', ['scanId' => $scanId]);
            return null;
        }

        return $this->decodeJsonBody($response, ['scanId' => $scanId]);
    }
}
