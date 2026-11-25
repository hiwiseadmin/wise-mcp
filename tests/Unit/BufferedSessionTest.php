<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\contract\ServerSessionInterface;
use wise\mcp\server\BufferedSession;

/**
 * 请求作用域通知缓冲测试（B1-18 / B1-19）
 */
class BufferedSessionTest extends TestCase
{
    public function testImplementsContractWithoutSessionIdentity(): void
    {
        $session = new BufferedSession();

        $this->assertInstanceOf(ServerSessionInterface::class, $session);
        $this->assertFalse(method_exists($session, 'getId'));
    }

    public function testAccumulatesNotificationsAndDrainsOnce(): void
    {
        $session = new BufferedSession();

        $this->assertTrue($session->canPush());
        $this->assertSame(0, $session->count());

        $session->notify('notifications/progress', ['progressToken' => 1, 'progress' => 0.5]);
        $session->notify('notifications/message', ['level' => 'info']);

        $this->assertSame(2, $session->count());

        $drained = $session->drain();

        $this->assertCount(2, $drained);
        $this->assertSame('2.0', $drained[0]['jsonrpc']);
        $this->assertSame('notifications/progress', $drained[0]['method']);
        $this->assertSame(['progressToken' => 1, 'progress' => 0.5], $drained[0]['params']);
        $this->assertSame('notifications/message', $drained[1]['method']);

        $this->assertSame([], $session->drain());
        $this->assertSame(0, $session->count());

        $session->notify('notifications/message', []);
        $this->assertCount(1, $session->drain());
    }
}
