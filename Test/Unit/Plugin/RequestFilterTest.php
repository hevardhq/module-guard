<?php
declare(strict_types=1);

namespace Hevard\Guard\Test\Unit\Plugin;

use Hevard\Guard\Model\RequestData;
use Hevard\Guard\Model\RequestDataBuilder;
use Hevard\Guard\Model\RequestMatcher;
use Hevard\Guard\Model\RuleProvider;
use Hevard\Guard\Plugin\RequestFilter;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\FrontControllerInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\HTTP\PhpEnvironment\Response;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class RequestFilterTest extends TestCase
{
    private ScopeConfigInterface&MockObject $scopeConfig;
    private RequestDataBuilder&MockObject $builder;
    private RuleProvider&MockObject $provider;
    private RequestMatcher&MockObject $matcher;
    private Response&MockObject $response;
    private LoggerInterface&MockObject $logger;
    private RemoteAddress&MockObject $remoteAddress;
    private Http&MockObject $request;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->scopeConfig->method('isSetFlag')->with('hevard_guard/general/enabled')->willReturn(true);
        $this->builder = $this->createMock(RequestDataBuilder::class);
        $this->provider = $this->createMock(RuleProvider::class);
        $this->matcher = $this->createMock(RequestMatcher::class);
        $this->response = $this->createMock(Response::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->remoteAddress = $this->createMock(RemoteAddress::class);
        $this->remoteAddress->method('getRemoteAddress')->willReturn('203.0.113.5');
        $this->request = $this->createMock(Http::class);
        $this->request->method('getMethod')->willReturn('POST');
        $this->request->method('getHeader')->willThrowException(new \InvalidArgumentException('Invalid header value detected'));
        $this->request->method('getServer')->willReturnMap([['HTTP_USER_AGENT', null, str_repeat('U', 300)]]);
        $this->builder->method('build')->willReturn(
            new RequestData('frontend', 'POST', 'a/b', '203.0.113.5', static fn (): array => ['keys' => [], 'values' => []])
        );
    }

    private function filter(?ScopeConfigInterface $scopeConfig = null): RequestFilter
    {
        $state = $this->createMock(State::class);
        $state->method('getAreaCode')->willReturn('frontend');
        return new RequestFilter(
            $scopeConfig ?? $this->scopeConfig,
            $state,
            $this->remoteAddress,
            $this->builder,
            $this->provider,
            $this->matcher,
            $this->response,
            $this->logger
        );
    }

    private function selectReturns(string ...$modes): void
    {
        $rules = [];
        foreach ($modes as $i => $mode) {
            $rules[] = ['id' => 'r' . $i, 'mode' => $mode, 'conditions' => []];
        }
        $this->provider->method('select')->with('frontend', 'POST')->willReturn(['rules' => $rules, 'input' => false]);
    }

    public function testBlockReturns403WithoutProceeding(): void
    {
        $this->selectReturns('block');
        $this->matcher->method('matches')->willReturn(true);
        $this->response->expects($this->once())->method('setHttpResponseCode')->with(403)->willReturnSelf();
        $this->response->expects($this->once())->method('setHeader')->with('Cache-Control', 'no-store', true)->willReturnSelf();
        $body = null;
        $this->response->expects($this->once())->method('setBody')->willReturnCallback(
            function (string $value) use (&$body) {
                $body = $value;
                return $this->response;
            }
        );
        $logged = null;
        $this->logger->expects($this->once())->method('info')->with('blocked', $this->callback(
            function (array $context) use (&$logged): bool {
                $this->assertSame(['rule', 'mode', 'area', 'method', 'path', 'ip', 'user_agent', 'ref'], array_keys($context));
                $this->assertSame('r0', $context['rule']);
                $this->assertSame(255, strlen($context['user_agent']));
                $logged = $context['ref'];
                return true;
            }
        ));
        $proceeded = false;
        $result = $this->filter()->aroundDispatch(
            $this->createMock(FrontControllerInterface::class),
            static function () use (&$proceeded) {
                $proceeded = true;
            },
            $this->request
        );
        $this->assertFalse($proceeded);
        $this->assertSame($this->response, $result);
        $this->assertMatchesRegularExpression('/^HG-[0-9A-HJKMNP-TV-Z]{8}$/', $logged);
        $this->assertSame('Forbidden. Blocked by Hevard Guard. Reference: ' . $logged, $body);
        $this->assertStringNotContainsString('r0', $body);
    }

    public function testReferencesAreRandomAndMatchThePattern(): void
    {
        $refs = [];
        for ($i = 0; $i < 200; $i++) {
            $ref = RequestFilter::reference();
            $this->assertMatchesRegularExpression('/^' . trim(RequestFilter::REF_PATTERN, '/') . '$/', $ref);
            $refs[$ref] = true;
        }
        $this->assertCount(200, $refs);
    }

    public function testBlockSurvivesLoggerFailure(): void
    {
        $this->selectReturns('block');
        $this->matcher->method('matches')->willReturn(true);
        $this->logger->method('info')->willThrowException(new \RuntimeException('disk full'));
        $this->response->expects($this->once())->method('setHttpResponseCode')->with(403)->willReturnSelf();
        $this->response->method('setHeader')->willReturnSelf();
        $this->response->method('setBody')->willReturnSelf();
        $result = $this->filter()->aroundDispatch(
            $this->createMock(FrontControllerInterface::class),
            static fn () => 'proceeded',
            $this->request
        );
        $this->assertSame($this->response, $result);
    }

    public function testLogModeProceeds(): void
    {
        $this->selectReturns('log', 'log');
        $this->matcher->method('matches')->willReturn(true);
        $this->logger->expects($this->exactly(2))->method('info')->with('logged', $this->callback(
            static fn (array $context): bool => !isset($context['ref'])
        ));
        $this->response->expects($this->never())->method('setHttpResponseCode');
        $result = $this->filter()->aroundDispatch(
            $this->createMock(FrontControllerInterface::class),
            static fn () => 'proceeded',
            $this->request
        );
        $this->assertSame('proceeded', $result);
    }

    public function testFirstBlockStopsEvaluationAfterLogMatches(): void
    {
        $this->selectReturns('log', 'block', 'block');
        $this->matcher->expects($this->exactly(2))->method('matches')->willReturn(true);
        $this->response->method('setHttpResponseCode')->willReturnSelf();
        $this->response->method('setHeader')->willReturnSelf();
        $this->logger->expects($this->exactly(2))->method('info');
        $this->filter()->aroundDispatch($this->createMock(FrontControllerInterface::class), static fn () => 'x', $this->request);
    }

    public function testNoMatchProceeds(): void
    {
        $this->selectReturns('block');
        $this->matcher->method('matches')->willReturn(false);
        $this->logger->expects($this->never())->method('info');
        $result = $this->filter()->aroundDispatch($this->createMock(FrontControllerInterface::class), static fn () => 'ok', $this->request);
        $this->assertSame('ok', $result);
    }

    public function testDisabledSkipsEverything(): void
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('isSetFlag')->willReturn(false);
        $this->provider->expects($this->never())->method('select');
        $result = $this->filter($scopeConfig)->aroundDispatch($this->createMock(FrontControllerInterface::class), static fn () => 'ok', $this->request);
        $this->assertSame('ok', $result);
    }

    public function testEmptyBucketSkipsBuilder(): void
    {
        $this->selectReturns();
        $this->builder->expects($this->never())->method('build');
        $this->remoteAddress->expects($this->never())->method('getRemoteAddress');
        $result = $this->filter()->aroundDispatch($this->createMock(FrontControllerInterface::class), static fn () => 'ok', $this->request);
        $this->assertSame('ok', $result);
    }

    public function testInternalErrorFailsOpen(): void
    {
        $this->provider->method('select')->willThrowException(new \RuntimeException('boom'));
        $this->logger->expects($this->once())->method('error');
        $result = $this->filter()->aroundDispatch($this->createMock(FrontControllerInterface::class), static fn () => 'ok', $this->request);
        $this->assertSame('ok', $result);
    }

    public function testExceptionFromProceedIsNotSwallowed(): void
    {
        $this->selectReturns();
        $this->logger->expects($this->never())->method('error');
        $this->expectException(\LogicException::class);
        $this->filter()->aroundDispatch(
            $this->createMock(FrontControllerInterface::class),
            static function () {
                throw new \LogicException('from Magento');
            },
            $this->request
        );
    }

    public function testRequestThatIsNotHttpIsPassedThrough(): void
    {
        $this->provider->expects($this->never())->method('select');
        $result = $this->filter()->aroundDispatch(
            $this->createMock(FrontControllerInterface::class),
            static fn () => 'ok',
            $this->createMock(RequestInterface::class)
        );
        $this->assertSame('ok', $result);
    }
}
