<?php
declare(strict_types=1);

namespace App\Test\TestCase\Jmap\Transport;

use Cake\TestSuite\TestCase;
use App\Jmap\Transport\JmapTransport;

class JmapTransportTest extends TestCase
{
    /**
     * Test session discovery process
     *
     * @return void
     */
    public function testSessionDiscoverySuccess(): void
    {
        // Mock HTTP client to return valid session response
        $transport = $this->getMockBuilder(JmapTransport::class)
            ->onlyMethods(['sendRequest'])
            ->getMock();
            
        $transport->method('sendRequest')
            ->willReturn(['sessionState' => 'valid', 'apiUrl' => 'https://jmap.example.com']);

        $session = $transport->discoverSession();
        $this->assertArrayHasKey('apiUrl', $session);
        $this->assertArrayHasKey('sessionState', $session);
    }

    /**
     * Test session discovery failure
     *
     * @return void
     */
    public function testSessionDiscoveryFailure(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('JMAP session discovery failed');

        $transport = $this->getMockBuilder(JmapTransport::class)
            ->onlyMethods(['sendRequest'])
            ->getMock();
            
        $transport->method('sendRequest')
            ->willReturn(null);

        $transport->discoverSession();
    }

    /**
     * Test email sending with valid parameters
     *
     * @return void
     */
    public function testSendEmailSuccess(): void
    {
        $transport = $this->getMockBuilder(JmapTransport::class)
            ->onlyMethods(['sendRequest'])
            ->getMock();
            
        $transport->method('sendRequest')
            ->willReturn(['sent' => true, 'id' => 'msg123']);

        $result = $transport->sendEmail([
            'to' => 'recipient@example.com',
            'subject' => 'Test Subject',
            'body' => 'Test body content'
        ]);

        $this->assertTrue($result['sent']);
        $this->assertArrayHasKey('id', $result);
    }

    /**
     * Test email sending with invalid parameters
     *
     * @return void
     */
    public function testSendEmailValidationFailure(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing required email parameters');

        $transport = new JmapTransport();
        $transport->sendEmail(['subject' => 'Incomplete data']);
    }

    /**
     * Test error mapping from JMAP responses
     *
     * @return void
     */
    public function testErrorMapping(): void
    {
        $transport = new JmapTransport();
        
        // Test authentication error mapping
        $authException = $transport->mapErrorToException(['type' => 'invalidCredentials']);
        $this->assertInstanceOf(\Cake\Network\Exception\ForbiddenException::class, $authException);

        // Test server error mapping
        $serverException = $transport->mapErrorToException(['type' => 'serverUnavailable']);
        $this->assertInstanceOf(\Cake\Network\Exception\InternalErrorException::class, $serverException);

        // Test rate limit error mapping
        $rateLimitException = $transport->mapErrorToException(['type' => 'rateLimitExceeded']);
        $this->assertInstanceOf(\Cake\Network\Exception\TooManyRequestsException::class, $rateLimitException);
    }

    /**
     * Test sending flow with retries
     *
     * @return void
     */
    public function testSendingFlowWithRetries(): void
    {
        $transport = $this->getMockBuilder(JmapTransport::class)
            ->onlyMethods(['sendRequest'])
            ->getMock();
            
        // First call fails, second succeeds
        $transport->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                ['error' => 'timeout'],
                ['sent' => true, 'id' => 'msg456']
            );

        $result = $transport->sendEmail([
            'to' => 'retry@example.com',
            'subject' => 'Retry Test',
            'body' => 'Testing retry mechanism'
        ]);

        $this->assertTrue($result['sent']);
    }
}