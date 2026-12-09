<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\OAuth\OAuthRegistrationController;
use App\OAuth\RedirectUriPolicy;
use App\Security\AuthRateLimiter;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

class OAuthRegistrationLogTest extends KernelTestCase
{
    private function controller(object $logger): OAuthRegistrationController
    {
        $c = static::getContainer();

        return new OAuthRegistrationController(
            $c->get(EntityManagerInterface::class),
            $c->get(ClockInterface::class),
            $c->get(RedirectUriPolicy::class),
            $c->get(AuthRateLimiter::class),
            $logger,
        );
    }

    public function testRejectionIsLoggedWithoutSensitiveParts(): void
    {
        self::bootKernel();
        $logger = new class extends AbstractLogger {
            /** @var list<array{string, string, array<string, mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context];
            }
        };
        $body = json_encode([
            'client_name' => 'Evil',
            'client_secret' => 'TOPSECRET',
            'redirect_uris' => ['https://user:pw@evil.example/cb?code=abc123#frag'],
            'grant_types' => ['implicit'],
            'token_endpoint_auth_method' => 'none',
        ], JSON_THROW_ON_ERROR);

        $response = $this->controller($logger)->register(Request::create('/api/oauth/register', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('invalid_redirect_uri', json_decode((string) $response->getContent(), true)['error']);
        $this->assertCount(1, $logger->records);
        [$level, , $context] = $logger->records[0];
        $this->assertSame('warning', $level);
        $this->assertSame('invalid_redirect_uri', $context['error']);
        $this->assertSame(1, $context['redirect_uri_count']);
        $this->assertSame(['https://evil.example/cb'], $context['redirect_uris']);
        $this->assertSame(['implicit'], $context['grant_types']);
        $this->assertSame('none', $context['token_endpoint_auth_method']);
        $this->assertIsArray($context['allowed_clients']);
        $dump = json_encode($logger->records, JSON_THROW_ON_ERROR);
        foreach (['TOPSECRET', 'abc123', 'user:pw', 'frag', 'Evil'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $dump);
        }
    }
}
