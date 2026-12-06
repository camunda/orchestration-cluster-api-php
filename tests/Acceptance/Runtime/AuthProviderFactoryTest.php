<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Runtime;

use Camunda\Orchestration\Auth\AuthProviderFactory;
use Camunda\Orchestration\Auth\BasicAuthProvider;
use Camunda\Orchestration\Auth\BearerAuthProvider;
use Camunda\Orchestration\Auth\NoneAuthProvider;
use Camunda\Orchestration\Auth\OAuthClientCredentialsProvider;
use Camunda\Orchestration\Config\CamundaConfiguration;
use Camunda\Orchestration\Config\ConfigResolver;
use Camunda\Orchestration\Http\HttpClientFactory;
use Camunda\Orchestration\Tests\Support\QueueHttpClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class AuthProviderFactoryTest extends TestCase
{
    public function testNoneStrategyYieldsAnonymousAccess(): void
    {
        $provider = AuthProviderFactory::fromConfiguration(new CamundaConfiguration('http://h/v2', 'NONE'));

        self::assertInstanceOf(NoneAuthProvider::class, $provider);
        self::assertSame([], $provider->getHeaders());
    }

    public function testBasicStrategyYieldsBasicHeader(): void
    {
        $provider = AuthProviderFactory::fromConfiguration(new CamundaConfiguration(
            restAddress: 'http://h/v2',
            authStrategy: 'BASIC',
            basicAuthUsername: 'demo',
            basicAuthPassword: 'pa:ss',
        ));

        self::assertInstanceOf(BasicAuthProvider::class, $provider);
        self::assertSame(['Authorization' => 'Basic ' . base64_encode('demo:pa:ss')], $provider->getHeaders());
    }

    public function testBearerStrategyYieldsStaticBearerHeader(): void
    {
        $provider = AuthProviderFactory::fromConfiguration(new CamundaConfiguration(
            restAddress: 'http://h/v2',
            authStrategy: 'BEARER',
            bearerToken: 'nano-token',
        ));

        self::assertInstanceOf(BearerAuthProvider::class, $provider);
        self::assertSame(['Authorization' => 'Bearer nano-token'], $provider->getHeaders());
        self::assertSame($provider->getHeaders(), $provider->getHeaders());
        self::assertStringNotContainsString('nano-token', print_r($provider, true));
    }

    public function testBasicHeaderEncodesNonAsciiCredentialsAsRawBytes(): void
    {
        $provider = new BasicAuthProvider('ünï', 'päss wörd');

        self::assertSame('Basic ' . base64_encode('ünï:päss wörd'), $provider->getHeaders()['Authorization']);
    }

    public function testOAuthStrategyBuildsAProviderThatUsesTheConfiguredEndpointAndCredentials(): void
    {
        $config = ConfigResolver::resolve(environment: [
            'CAMUNDA_CLIENT_ID' => 'my-client',
            'CAMUNDA_CLIENT_SECRET' => 'my-secret',
            'CAMUNDA_OAUTH_URL' => 'https://idp.example.test/token',
            'CAMUNDA_TOKEN_AUDIENCE' => 'my-audience',
        ]);
        $http = new QueueHttpClient(new Response(200, [], '{"access_token":"abc","expires_in":3600}'));

        $provider = AuthProviderFactory::fromConfiguration($config, $http);

        self::assertInstanceOf(OAuthClientCredentialsProvider::class, $provider);
        self::assertSame('Bearer abc', $provider->getHeaders()['Authorization']);
        self::assertCount(1, $http->requests);
        self::assertSame('https://idp.example.test/token', (string) $http->requests[0]->getUri());
        parse_str((string) $http->requests[0]->getBody(), $form);
        self::assertSame('my-client', $form['client_id']);
        self::assertSame('my-secret', $form['client_secret']);
        self::assertSame('my-audience', $form['audience']);
    }

    public function testOAuthStrategyUsesDefaultEndpointAndAudienceWhenUnset(): void
    {
        $config = ConfigResolver::resolve(environment: [
            'CAMUNDA_CLIENT_ID' => 'c',
            'CAMUNDA_CLIENT_SECRET' => 's',
        ]);
        $http = new QueueHttpClient(new Response(200, [], '{"access_token":"abc"}'));

        AuthProviderFactory::fromConfiguration($config, $http)->getHeaders();

        self::assertSame('https://login.cloud.camunda.io/oauth/token', (string) $http->requests[0]->getUri());
        parse_str((string) $http->requests[0]->getBody(), $form);
        self::assertSame('zeebe.camunda.io', $form['audience']);
    }

    public function testOAuthProviderBuildsATokenClientWhenNoneIsInjected(): void
    {
        $config = ConfigResolver::resolve(environment: [
            'CAMUNDA_CLIENT_ID' => 'c',
            'CAMUNDA_CLIENT_SECRET' => 's',
        ]);

        // Building must not touch the network: the token is only requested on first use.
        self::assertInstanceOf(
            OAuthClientCredentialsProvider::class,
            AuthProviderFactory::fromConfiguration($config),
        );
    }

    private function mtlsConfig(): CamundaConfiguration
    {
        return ConfigResolver::resolve(environment: [
            'CAMUNDA_CLIENT_ID' => 'c',
            'CAMUNDA_CLIENT_SECRET' => 's',
            'CAMUNDA_OAUTH_URL' => 'https://idp.example.test/token',
            'CAMUNDA_MTLS_CERT_PATH' => '/certs/client.pem',
            'CAMUNDA_MTLS_KEY_PATH' => '/certs/client.key',
            'CAMUNDA_MTLS_CA_PATH' => '/certs/ca.pem',
            'CAMUNDA_MTLS_KEY_PASSPHRASE' => 'pw',
        ]);
    }

    public function testTokenRequestCarriesTheMtlsAndCustomCaOptions(): void
    {
        $seen = [];
        $handler = static function (RequestInterface $request, array $options) use (&$seen) {
            $seen = $options;
            return Create::promiseFor(new Response(200, [], '{"access_token":"abc","expires_in":3600}'));
        };
        $config = $this->mtlsConfig();

        $provider = AuthProviderFactory::fromConfiguration($config, HttpClientFactory::createTokenClient($config, $handler));

        self::assertSame('Bearer abc', $provider->getHeaders()['Authorization']);
        self::assertSame(['/certs/client.pem', 'pw'], $seen['cert'] ?? null);
        self::assertSame(['/certs/client.key', 'pw'], $seen['ssl_key'] ?? null);
        self::assertSame('/certs/ca.pem', $seen['verify'] ?? null);
    }

    public function testDefaultTokenClientUsesTheMtlsAndCustomCaOptions(): void
    {
        $provider = AuthProviderFactory::fromConfiguration($this->mtlsConfig());

        $client = (new \ReflectionProperty(OAuthClientCredentialsProvider::class, 'httpClient'))->getValue($provider);
        self::assertInstanceOf(GuzzleClient::class, $client);
        $seen = [];
        $handler = static function (RequestInterface $request, array $options) use (&$seen) {
            $seen = $options;
            return Create::promiseFor(new Response(200, [], '{"access_token":"abc"}'));
        };
        $client->send(new \GuzzleHttp\Psr7\Request('POST', 'https://idp.example.test/token'), ['handler' => $handler]);

        self::assertSame(['/certs/client.pem', 'pw'], $seen['cert'] ?? null);
        self::assertSame(['/certs/client.key', 'pw'], $seen['ssl_key'] ?? null);
        self::assertSame('/certs/ca.pem', $seen['verify'] ?? null);
    }

    public function testForkedChildTokenClientUsesTheMtlsAndCustomCaOptions(): void
    {
        $child = \Camunda\Orchestration\CamundaClient::fromConfiguration($this->mtlsConfig())->forChildProcess();

        $httpClient = (new \ReflectionProperty(\Camunda\Orchestration\CamundaClient::class, 'httpClientFactory'))->getValue($child);
        self::assertIsCallable($httpClient);
        $factoryRef = new \ReflectionFunction(\Closure::fromCallable($httpClient));
        $vars = $factoryRef->getStaticVariables();
        self::assertArrayHasKey('auth', $vars);
        $method = new \ReflectionMethod(\Camunda\Orchestration\CamundaClient::class, 'childAuth');
        $childAuth = $method->invoke(null, $this->mtlsConfig(), $vars['auth']);
        self::assertInstanceOf(OAuthClientCredentialsProvider::class, $childAuth);
        $client = (new \ReflectionProperty(OAuthClientCredentialsProvider::class, 'httpClient'))->getValue($childAuth);
        self::assertInstanceOf(GuzzleClient::class, $client);
        $seen = [];
        $handler = static function (RequestInterface $request, array $options) use (&$seen) {
            $seen = $options;
            return Create::promiseFor(new Response(200, [], '{"access_token":"abc"}'));
        };
        $client->send(new \GuzzleHttp\Psr7\Request('POST', 'https://idp.example.test/token'), ['handler' => $handler]);

        self::assertSame(['/certs/client.pem', 'pw'], $seen['cert'] ?? null);
        self::assertSame(['/certs/client.key', 'pw'], $seen['ssl_key'] ?? null);
        self::assertSame('/certs/ca.pem', $seen['verify'] ?? null);
    }
}
