<?php
declare(strict_types=1);

namespace Hevard\Guard\Plugin;

use Hevard\Guard\Model\RequestDataBuilder;
use Hevard\Guard\Model\RequestMatcher;
use Hevard\Guard\Model\RuleProvider;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\FrontControllerInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\App\State;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\HTTP\PhpEnvironment\Request;
use Magento\Framework\HTTP\PhpEnvironment\Response;
use Psr\Log\LoggerInterface;

/**
 * Checks every request (all areas) against the active rules before Magento dispatches it.
 */
class RequestFilter
{
    public const XML_PATH_ENABLED = 'hevard_guard/general/enabled';
    /** Crockford base32: no I, L, O, U, so a reference read off a screenshot can't be mistyped as another. */
    public const REF_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    public const REF_PATTERN = '/HG-[0-9A-HJKMNP-TV-Z]{8}/';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly State $appState,
        private readonly RemoteAddress $remoteAddress,
        private readonly RequestDataBuilder $builder,
        private readonly RuleProvider $ruleProvider,
        private readonly RequestMatcher $matcher,
        private readonly ResponseInterface $response,
        private readonly LoggerInterface $logger
    ) {
    }

    public function aroundDispatch(FrontControllerInterface $subject, callable $proceed, RequestInterface $request)
    {
        try {
            $blocked = $this->evaluate($request);
        } catch (\Throwable $e) {
            // Fail open: a broken rule or filesystem problem must never take the store down.
            $this->logger->error('Hevard_Guard filter error, request allowed', ['exception' => $e->getMessage()]);
            $blocked = null;
        }
        return $blocked ?? $proceed($request);
    }

    private function evaluate(RequestInterface $request): ?ResponseInterface
    {
        if (!$request instanceof Request || !$this->scopeConfig->isSetFlag(self::XML_PATH_ENABLED)) {
            return null;
        }
        $area = (string)$this->appState->getAreaCode();
        $selected = $this->ruleProvider->select($area, (string)$request->getMethod());
        if ($selected['rules'] === []) {
            return null;
        }

        $data = $this->builder->build($request, $area, (string)$this->remoteAddress->getRemoteAddress());
        foreach ($selected['rules'] as $rule) {
            if (!$this->matcher->matches($rule, $data)) {
                continue;
            }
            $block = $rule['mode'] === 'block';
            $ref = $block ? self::reference() : null;
            // A decided block must never turn into "allowed" because logging failed.
            try {
                $this->logger->info($block ? 'blocked' : 'logged', [
                    'rule' => $rule['id'],
                    'mode' => $rule['mode'],
                    'area' => $area,
                    'method' => $data->method(),
                    'path' => $data->path(),
                    'ip' => $data->ip(),
                    // getServer, not getHeader: Laminas header parsing throws on control bytes an attacker can send.
                    'user_agent' => substr((string)$request->getServer('HTTP_USER_AGENT'), 0, 255),
                ] + ($ref !== null ? ['ref' => $ref] : []));
            } catch (\Throwable $e) {
                // nothing sensible to do: the logger itself failed
            }
            if ($block) {
                return $this->forbidden($ref);
            }
        }
        return null;
    }

    /**
     * Random, so the page never tells an attacker which rule fired. The admin looks it up in the block log.
     */
    public static function reference(): string
    {
        $ref = 'HG-';
        foreach (str_split(random_bytes(8)) as $byte) {
            $ref .= self::REF_ALPHABET[ord($byte) & 31];
        }
        return $ref;
    }

    private function forbidden(string $ref): ResponseInterface
    {
        if (!$this->response instanceof Response) {
            throw new \LogicException('Hevard_Guard cannot block: unsupported response class ' . get_class($this->response));
        }
        $this->response->setHttpResponseCode(403);
        $this->response->setHeader('Cache-Control', 'no-store', true);
        $this->response->setBody('Forbidden. Blocked by Hevard Guard. Reference: ' . $ref);
        return $this->response;
    }
}
