<?php

declare(strict_types=1);

namespace QuietMetrics\Tests;

use PHPUnit\Framework\TestCase;
use QuietMetrics\Client;

/**
 * Preuve de rendu : le jeton que le site écrit dans sa page et joint à sa
 * page vue signée. Le format est un contrat avec la plateforme, rejoué de
 * bout en bout par SdkContractTest côté plateforme.
 */
final class ProofTest extends TestCase
{
    private static CaptureServer $server;

    public static function setUpBeforeClass(): void
    {
        self::$server = new CaptureServer;
        self::$server->start();
    }

    public static function tearDownAfterClass(): void
    {
        self::$server->stop();
    }

    protected function setUp(): void
    {
        self::$server->reset();
    }

    private function client(?string $secret = 'qm_sec_test'): Client
    {
        return new Client('qm_pub_test', $secret, ['endpoint' => self::$server->endpoint(), 'async' => false]);
    }

    /** @return array<string, mixed> */
    private function lastPayload(): array
    {
        return json_decode(self::$server->requests()[0]['body'], true);
    }

    public function test_no_token_without_a_secret_key(): void
    {
        $this->assertNull($this->client(null)->newProofToken());
        $this->assertNull($this->client('')->newProofToken());
    }

    public function test_no_token_nor_tag_without_a_public_key(): void
    {
        $client = new Client('', 'qm_sec_test', ['endpoint' => self::$server->endpoint(), 'async' => false]);

        $this->assertNull($client->newProofToken());
        $this->assertSame('', $client->proofTag('1800000000.0123456789abcdef.0123456789abcdef0123456789abcdef'));
    }

    public function test_two_tokens_differ(): void
    {
        $client = $this->client();

        $this->assertNotSame($client->newProofToken(), $client->newProofToken());
    }

    public function test_the_token_has_the_documented_shape(): void
    {
        $token = (string) $this->client()->newProofToken();

        $this->assertMatchesRegularExpression('/^\d{10}\.[a-f0-9]{16}\.[a-f0-9]{32}$/', $token);
        $this->assertSame(60, strlen($token));

        [$ts, $nonce, $mac] = explode('.', $token);
        $this->assertEqualsWithDelta(time(), (int) $ts, 2);
        $this->assertSame(substr(hash_hmac('sha256', Client::PROOF_CONTEXT . '|' . $ts . '|' . $nonce, 'qm_sec_test'), 0, 32), $mac);
    }

    public function test_a_pageview_carries_the_proof_only_when_given(): void
    {
        $client = $this->client();
        $token = (string) $client->newProofToken();

        $client->pageview(['url' => 'https://site.fr/', 'proof' => $token]);
        $this->assertSame($token, $this->lastPayload()['pr']);

        self::$server->reset();
        $client->pageview(['url' => 'https://site.fr/']);
        $this->assertArrayNotHasKey('pr', $this->lastPayload());
    }

    public function test_an_event_never_carries_the_proof(): void
    {
        $client = $this->client();

        $client->event('achat', [], ['url' => 'https://site.fr/', 'proof' => (string) $client->newProofToken()]);

        $this->assertArrayNotHasKey('pr', $this->lastPayload());
    }

    public function test_the_tag_escapes_its_attributes(): void
    {
        $client = new Client('qm_pub_"><x', 'qm_sec_test', ['endpoint' => 'https://stats.example.org/api/v1/collect']);

        $this->assertSame(
            '<script defer src="https://stats.example.org/qm.js" data-site="qm_pub_&quot;&gt;&lt;x" data-mode="confirm" data-proof="a&lt;b"></script>',
            $client->proofTag('a<b'),
        );
    }

    public function test_the_tag_points_at_the_default_platform(): void
    {
        $token = (string) $this->client()->newProofToken();

        $this->assertSame(
            '<script defer src="https://quietmetrics.dev/qm.js" data-site="qm_pub_test" data-mode="confirm" data-proof="' . $token . '"></script>',
            (new Client('qm_pub_test', 'qm_sec_test'))->proofTag($token),
        );
    }
}
