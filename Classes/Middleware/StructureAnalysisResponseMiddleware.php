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
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 */

namespace MindfulMarkup\MindfulA11y\Middleware;

use Masterminds\HTML5;
use MindfulMarkup\MindfulA11y\Domain\Model\StructureAnalysisTicket;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\StringUtility;

/** Converts a validated frontend response into an isolated iframe analysis document. */
final readonly class StructureAnalysisResponseMiddleware implements MiddlewareInterface
{
    use HtmlResponseTrait;

    public function __construct(
        private StreamFactoryInterface $streamFactory,
        private StructureAnalysisResponseHardener $hardener,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $ticket = StructureAnalysisTicket::fromRequest($request);
        if ($ticket === null) {
            return $handler->handle($request);
        }

        $routing = $request->getAttribute('routing');
        if (!$routing instanceof PageArguments || $routing->getPageId() !== $ticket->pageId) {
            // The signed ticket authorizes exactly one page. Any other resolved
            // route is rejected before frontend controllers, content objects or
            // plugins can execute with the ticket's preview visibility.
            $response = $this->hardener->createMinimalHtmlResponse(403);
        } else {
            $response = $handler->handle($request);
        }

        $redirectStatus = $response->getStatusCode();
        if ($redirectStatus >= 300 && $redirectStatus < 400) {
            // Never let the sandboxed frame follow a redirect off the signed
            // target: replace it with an analyzable error document (this also
            // drops the Location header).
            $response = $this->hardener->createMinimalHtmlResponse($redirectStatus);
        }

        if (!$this->isHtmlResponse($response)) {
            // Never expose active non-HTML content such as SVG under a preview
            // capability. A successful non-HTML response becomes an explicit
            // analysis error; existing error status codes are preserved.
            $status = $response->getStatusCode();
            $response = $this->hardener->createMinimalHtmlResponse($status >= 200 && $status < 300 ? 415 : $status);
        }

        $contentType = $response->getHeaderLine('Content-Type');
        if (str_starts_with(strtolower($contentType), 'application/xhtml+xml')) {
            // The runner below is inserted with HTML rules and contains raw,
            // XML-significant JavaScript (`&&`, `<`), so the rewritten body is
            // not well-formed XML and an XML parse would never execute it.
            // Re-label the analysis copy as text/html (any charset parameter is
            // preserved); browsers parse XHTML markup fine with the HTML parser.
            $response = $response->withHeader(
                'Content-Type',
                'text/html' . substr($contentType, strlen('application/xhtml+xml')),
            );
        }

        $nonce = StringUtility::base64urlEncode(random_bytes(18));
        $runnerFile = GeneralUtility::getFileAbsFileName(
            'EXT:mindfula11y/Resources/Public/JavaScript/service/structure/runner.js'
        );
        $runnerScript = $runnerFile !== '' && is_file($runnerFile) && is_readable($runnerFile)
            ? (string)file_get_contents($runnerFile)
            : '';
        if ($runnerScript === '') {
            // The bundled runner is missing (broken build/deploy). Without it
            // the framed document cannot report results. Discard the privileged
            // frontend body and return a non-scripted, non-cacheable error.
            return $this->hardener->createNonScriptedErrorResponse($ticket->backendOrigin);
        }
        // The framed document runs in an opaque origin (the iframe sandbox has
        // no `allow-same-origin`), so an external `type="module"` `src` is
        // fetched cross-origin and refused by CORS — the static asset carries no
        // `Access-Control-Allow-Origin`. Inline the self-contained runner bundle
        // instead: inline module scripts are never CORS-checked, and the
        // document CSP below authorizes this one by its nonce.
        $marker = sprintf(
            '<script id="mindfula11y-structure-analysis-runner" type="module" nonce="%s" data-request-id="%s" data-backend-origin="%s" data-status="%d">%s</script>',
            htmlspecialchars($nonce, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            htmlspecialchars($ticket->requestId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            htmlspecialchars($ticket->backendOrigin, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            $response->getStatusCode(),
            // Defuse any literal `</script>` in the bundle so it cannot close the
            // inline element early (esbuild output currently contains none).
            str_ireplace('</script', '<\/script', $runnerScript),
        );
        $rewrittenContent = $this->prepareAnalysisHtml((string)$response->getBody(), $marker);
        if ($rewrittenContent === null) {
            return $this->hardener->createNonScriptedErrorResponse($ticket->backendOrigin);
        }

        $contentSecurityPolicy = "script-src 'nonce-{$nonce}' 'strict-dynamic'; object-src 'none'; frame-src 'none'; form-action 'none'; base-uri 'self'; frame-ancestors " . $ticket->backendOrigin;
        return $this->hardener->harden($response, $contentSecurityPolicy)
            ->withBody($this->streamFactory->createStream($rewrittenContent));
    }

    /**
     * Keep the original document bytes and encoding. Only the two meta
     * directives and the runner insertion point need rewriting.
     */
    private function prepareAnalysisHtml(string $html, string $marker): ?string
    {
        // A tag ends outside quoted attribute values. Skip comments and raw
        // text by their closing delimiter so literal markup in them is inert.
        $tokens = <<<'REGEX'
            ~ <!-- | <!\[CDATA\[ | <(?<name>/?[a-z][^\s/>]*|[!?]) (?: [^>"']++ | "[^"]*+" | '[^']*+' )*+ > ~ix
            REGEX;
        $parser = new HTML5();
        $result = '';
        $copied = $offset = 0;
        $inserted = false;
        $fallbackOffset = 0;
        while (($match = preg_match($tokens, $html, $token, PREG_OFFSET_CAPTURE, $offset)) === 1) {
            [$tag, $start] = $token[0];
            $offset = $start + strlen($tag);
            $name = strtolower($token['name'][0] ?? '');
            if ($name === '') {
                $end = $tag === '<!--' ? '~--!?>~' : '~\]\]>~';
                if (!preg_match($end, $html, $close, PREG_OFFSET_CAPTURE, $offset)) {
                    break;
                }
                $offset = $close[0][1] + strlen($close[0][0]);
            } elseif (in_array($name, ['script', 'style', 'title', 'textarea', 'iframe', 'noscript', 'noembed', 'noframes', 'xmp'], true)) {
                if (!preg_match("~</$name(?=[\\s/>])~i", $html, $close, PREG_OFFSET_CAPTURE, $offset)) {
                    break;
                }
                $offset = $close[0][1];
            } elseif ($copied === 0 && $name === '!' && preg_match('~^<!doctype\s~i', $tag)) {
                $fallbackOffset = $offset;
            } elseif ($name === 'meta' && stripos($tag, 'http-equiv') !== false) {
                // PHP 8.2 invalidates the child when its temporary fragment is released.
                $fragment = $parser->loadHTMLFragment($tag);
                $meta = $fragment->firstChild;
                if ($meta instanceof \DOMElement
                    && in_array(strtolower($meta->getAttribute('http-equiv')), ['refresh', 'content-security-policy'], true)
                ) {
                    $result .= substr($html, $copied, $start - $copied);
                    $copied = $offset;
                }
            } elseif ($name === '/body' && !$inserted) {
                $result .= substr($html, $copied, $start - $copied) . $marker;
                $copied = $start;
                $inserted = true;
            }
        }

        if ($match === false) {
            return null;
        }
        $result .= substr($html, $copied);
        // An omitted </body> is valid. Keep the doctype in front of the runner
        // so the analysis uses the same layout mode as the original page.
        return $inserted ? $result : substr_replace($result, $marker, $fallbackOffset, 0);
    }
}
