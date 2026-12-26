<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\server\SessionStore;

/**
 * MCP 会话治理测试（B2-5）
 *
 * 覆盖：会话创建/销毁、总量上限、空闲回收、进程内镜像重置。
 * 单元测试环境下缓存不可用，因此实际走的是内存回落路径 —— 这也正是
 * 常驻运行时（Swoole 单 worker）的最坏情况，覆盖它更有意义。
 */
class SessionStoreTest extends TestCase
{
    protected function setUp(): void
    {
        SessionStore::reset();
    }

    protected function tearDown(): void
    {
        SessionStore::reset();
    }

    public function testCreateReturnsUsableSession(): void
    {
        $store = new SessionStore(['enable' => true, 'max_sessions' => 10]);

        $id = $store->create(['client' => 'test']);

        $this->assertNotNull($id);
        $this->assertNotSame('', $id);
        $this->assertTrue($store->exists($id));
        $this->assertSame(1, $store->count());
    }

    public function testCreateReturnsNullWhenDisabled(): void
    {
        $store = new SessionStore(['enable' => false]);

        $this->assertNull($store->create());
    }

    public function testMaxSessionsIsEnforced(): void
    {
        $store = new SessionStore(['enable' => true, 'max_sessions' => 2]);

        $this->assertNotNull($store->create());
        $this->assertNotNull($store->create());

        $this->assertTrue($store->atCapacity());
        $this->assertNull($store->create(), '达到上限后必须拒绝，而不是无限增长');
    }

    public function testDestroyFreesCapacity(): void
    {
        $store = new SessionStore(['enable' => true, 'max_sessions' => 1]);

        $first = $store->create();
        $this->assertNotNull($first);
        $this->assertNull($store->create());

        $store->destroy($first);

        $this->assertFalse($store->exists($first));
        $this->assertSame(0, $store->count());
        $this->assertNotNull($store->create());
    }

    public function testMaxSessionsZeroMeansUnlimited(): void
    {
        $store = new SessionStore(['enable' => true, 'max_sessions' => 0]);

        for ($i = 0; $i < 5; $i++) {
            $this->assertNotNull($store->create());
        }

        $this->assertFalse($store->atCapacity());
    }

    public function testPruneKeepsFreshSessions(): void
    {
        $store = new SessionStore(['enable' => true, 'ttl' => 1800]);
        $store->create();

        $this->assertSame(0, $store->prune(), '未超时的会话不应被回收');
        $this->assertSame(1, $store->count());
    }

    public function testResetClearsProcessMirror(): void
    {
        $store = new SessionStore(['enable' => true, 'max_sessions' => 5]);
        $store->create();

        SessionStore::reset();

        $this->assertSame(0, $store->count());
        $this->assertFalse($store->atCapacity());
    }

    public function testPendingNotificationsAreDrained(): void
    {
        $store = new SessionStore(['enable' => true]);
        $id    = $store->create();
        $this->assertNotNull($id);

        $store->push($id, ['method' => 'notifications/message', 'params' => ['level' => 'info']]);
        $store->push($id, ['method' => 'notifications/progress', 'params' => []]);

        $drained = $store->drain($id);
        $this->assertCount(2, $drained);

        $this->assertSame([], $store->drain($id));
    }

    public function testPushToUnknownSessionIsIgnored(): void
    {
        $store = new SessionStore(['enable' => true]);

        $store->push('deadbeef', ['method' => 'x']);

        $this->assertFalse($store->exists('deadbeef'));
    }

    public function testMetaReadWriteAndMissingSession(): void
    {
        $store = new SessionStore(['enable' => true]);
        $id    = $store->create(['client' => 'x']);
        $this->assertNotNull($id);

        $this->assertNull($store->getMeta($id, 'log_level'));
        $this->assertSame('fallback', $store->getMeta($id, 'log_level', 'fallback'));

        $store->setMeta($id, 'log_level', 'debug');
        $this->assertSame('debug', $store->getMeta($id, 'log_level'));

        $store->setMeta('unknown-session', 'log_level', 'debug');
        $this->assertNull($store->getMeta('unknown-session', 'log_level'));
    }
}
