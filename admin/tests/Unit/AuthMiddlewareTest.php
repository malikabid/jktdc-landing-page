<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Middleware\AuthMiddleware;
use App\Services\JwtService;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * AuthMiddleware must answer 401 only for a bad token. An exception thrown by the
 * handler (a controller or service failure) must not be reported as an expired login.
 */
class AuthMiddlewareTest extends TestCase
{
    private JwtService $jwt;

    protected function setUp(): void
    {
        $this->jwt = new JwtService([
            'secret' => 'test-secret-for-auth-middleware-tests',
            'algorithm' => 'HS256',
            'expiration' => 3600,
        ]);
    }

    private function middleware(): AuthMiddleware
    {
        $jwt = $this->jwt;
        $container = new class ($jwt) implements ContainerInterface {
            public function __construct(private JwtService $jwt)
            {
            }

            public function get(string $id): mixed
            {
                if ($id !== 'jwt') {
                    throw new RuntimeException("Unexpected service {$id}");
                }

                return $this->jwt;
            }

            public function has(string $id): bool
            {
                return $id === 'jwt';
            }
        };

        return new AuthMiddleware($container);
    }

    private function requestWithToken(?string $token): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('PUT', '/admin/api/booking-settings');

        return $token === null ? $request : $request->withHeader('Authorization', 'Bearer ' . $token);
    }

    private function handler(callable $behaviour): RequestHandlerInterface
    {
        return new class ($behaviour) implements RequestHandlerInterface {
            /** @var callable */
            private $behaviour;

            public function __construct(callable $behaviour)
            {
                $this->behaviour = $behaviour;
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->behaviour)($request);
            }
        };
    }

    public function testInvalidTokenReturns401(): void
    {
        $response = $this->middleware()(
            $this->requestWithToken('not.a.valid.token'),
            $this->handler(fn () => new Response(200))
        );

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('Invalid or expired token', (string) $response->getBody());
    }

    public function testMissingTokenReturns401(): void
    {
        $response = $this->middleware()(
            $this->requestWithToken(null),
            $this->handler(fn () => new Response(200))
        );

        $this->assertSame(401, $response->getStatusCode());
    }

    public function testValidTokenPassesThroughToHandler(): void
    {
        $token = $this->jwt->generateToken(['user_id' => 7, 'role' => 'super_admin']);
        $seenUserId = null;

        $response = $this->middleware()(
            $this->requestWithToken($token),
            $this->handler(function (ServerRequestInterface $request) use (&$seenUserId) {
                $seenUserId = $request->getAttribute('user_id');

                return new Response(200);
            })
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(7, $seenUserId);
    }

    public function testHandlerErrorIsNotReportedAsExpiredLogin(): void
    {
        $token = $this->jwt->generateToken(['user_id' => 7, 'role' => 'super_admin']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_SETTINGS_KEY is not configured or invalid.');

        // The handler's exception must reach the caller, not become a 401 response.
        $this->middleware()(
            $this->requestWithToken($token),
            $this->handler(function () {
                throw new RuntimeException('APP_SETTINGS_KEY is not configured or invalid.');
            })
        );
    }
}
