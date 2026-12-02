<?php

namespace Tests\Unit;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;
use Ratchet\RFC6455\Handshake\RequestVerifier;
use Ratchet\RFC6455\Handshake\ServerNegotiator;

class ReverbHandshakeTest extends TestCase
{
    public function test_installed_reverb_dependencies_can_complete_a_websocket_handshake(): void
    {
        $request = new Request('GET', 'http://localhost/app/test-key', [
            'Connection' => 'Upgrade',
            'Upgrade' => 'websocket',
            'Sec-WebSocket-Version' => '13',
            'Sec-WebSocket-Key' => base64_encode('0123456789abcdef'),
        ]);
        $response = (new ServerNegotiator(new RequestVerifier, new HttpFactory))->handshake($request);
        $this->assertSame(101, $response->getStatusCode());
        $this->assertSame('websocket', $response->getHeaderLine('Upgrade'));
    }
}
