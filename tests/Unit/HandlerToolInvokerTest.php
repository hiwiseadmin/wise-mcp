<?php
declare(strict_types=1);

namespace wise\mcp\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\mcp\dto\ToolDefinition;
use wise\mcp\execution\HandlerToolInvoker;

/**
 * 默认工具执行器测试
 *
 * 覆盖 B-2 收敛后的执行语义：写保护门禁、异常归一、业务错误判定。
 * 注意：这些用例针对「未安装 wise-agent」的降级路径，因此不涉及事件链。
 */
class HandlerToolInvokerTest extends TestCase
{
    public function testWriteToolIsBlockedWhenAllowWriteIsFalse(): void
    {
        $tool = $this->tool('demo.write', fn(array $a) => '{"ok":1}', ['requires_confirmation' => true]);

        $result = (new HandlerToolInvoker(['allow_write' => false]))->invoke($tool, []);

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['blocked'], '写操作必须被标记为 blocked');
        $this->assertSame('', $result['content'], '拦截时不得回显工具输出');
    }

    public function testWriteToolRunsWhenAllowWriteIsTrue(): void
    {
        $tool = $this->tool('demo.write', fn(array $a) => '{"ok":1}', ['requires_confirmation' => true]);

        $result = (new HandlerToolInvoker(['allow_write' => true]))->invoke($tool, []);

        $this->assertTrue($result['ok']);
        $this->assertFalse($result['blocked']);
        $this->assertSame('{"ok":1}', $result['content']);
    }

    public function testAllowWriteDefaultsToFailClosed(): void
    {
        $tool = $this->tool('demo.write', fn(array $a) => 'ok', ['requires_confirmation' => true]);

        $result = (new HandlerToolInvoker([]))->invoke($tool, []);

        $this->assertTrue($result['blocked'], '缺省不得 fail-open');
    }

    public function testReadToolIsNotAffectedByAllowWrite(): void
    {
        $tool = $this->tool('demo.read', fn(array $a) => 'content');

        $result = (new HandlerToolInvoker(['allow_write' => false]))->invoke($tool, []);

        $this->assertTrue($result['ok']);
        $this->assertSame('content', $result['content']);
    }

    public function testHandlerExceptionIsNormalised(): void
    {
        $tool = $this->tool('demo.boom', function (array $a) {
            throw new \RuntimeException('/var/www/secret.php: SQLSTATE[42S02]');
        });

        $result = (new HandlerToolInvoker())->invoke($tool, []);

        $this->assertFalse($result['ok']);
        $this->assertFalse($result['blocked'], '执行失败与策略拦截是两种语义');
        $this->assertSame('工具执行失败', $result['reason']);
        $this->assertSame('', $result['content'], '不得把异常原文回传给客户端');
    }

    public function testBusinessErrorPayloadMarksResultAsFailed(): void
    {
        $tool = $this->tool('demo.err', fn(array $a) => '{"error":"记录不存在"}');

        $result = (new HandlerToolInvoker())->invoke($tool, []);

        $this->assertFalse($result['ok']);
    }

    public function testNullErrorPayloadIsNotTreatedAsFailure(): void
    {
        $tool = $this->tool('demo.null', fn(array $a) => '{"error":null,"data":{"id":1}}');

        $result = (new HandlerToolInvoker())->invoke($tool, []);

        $this->assertTrue($result['ok'], '{"error":null} 是正常业务返回，不能判失败');
    }

    public function testContextSourceIsAccepted(): void
    {
        $tool = $this->tool('demo.read', fn(array $a) => 'ok');

        $result = (new HandlerToolInvoker())->invoke($tool, [], ['source' => 'mcp', 'tool' => 'demo.read']);

        $this->assertTrue($result['ok']);
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function tool(string $name, callable $handler, array $meta = []): ToolDefinition
    {
        return new ToolDefinition($name, 'test tool', [], $handler, $meta);
    }
}
