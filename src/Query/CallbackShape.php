<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query;

use Hyperf\ModelCache\Exception\QueryCacheSerializationException;

/**
 * 在 JSON 解码前检查候选协议的结构和资源预算，不分配节点树或构造对象。
 * @internal
 * @prompt 这里只验证外壳与结构；业务类型、规范 Base64 和模型许可仍需语义校验。
 */
final class CallbackShape
{
    private int $offset = 0;

    /**
     * 每次预检独占游标，避免失败后复用剩余预算。
     * @param string $payload 已检查字节上限的紧凑位置数组
     * @param int $remaining 剩余带类型节点数，含键
     * @param int $depthLimit 业务节点最大深度，根节点为一
     * @return void
     * @prompt PHP 字符串按值共享，扫描期间不得改写或复制剩余载荷。
     */
    private function __construct(private readonly string $payload, private int $remaining, private readonly int $depthLimit)
    {
    }

    /**
     * 在展开前检查完整外壳、根和结束位置。
     * @param string $payload 待验证的完整载荷
     * @param string $verification 调用方计算的身份摘要
     * @param int $nodes 允许的最大节点数
     * @param int $depth 允许的业务深度
     * @param int $bytes 扣除关联后的可用载荷字节数
     * @return void
     * @throws QueryCacheSerializationException 外壳、结构或预算不合规
     * @prompt 不允许跳过空白或转义，否则紧凑格式的快速计数可能漏掉节点。
     */
    public static function check(string $payload, string $verification, int $nodes = 16384, int $depth = 32, int $bytes = 1048576): void
    {
        // 先限制扫描工作量，超长输入不执行任何字符串搜索。
        if (strlen($payload) > $bytes) {
            throw new QueryCacheSerializationException('Callback byte limit.');
        }
        // 外壳占一个前缀，正常节点均以同一前缀起始；精确计数仍由递归完成。
        if (substr_count($payload, '["') > $nodes + 1) {
            throw new QueryCacheSerializationException('Callback node limit.');
        }
        $reader = new self($payload, $nodes, $depth);
        $reader->expect('["callback-query",1,"' . $verification . '",');
        $reader->node(1);
        $reader->expect(']');
        // 不允许在第一个有效结果之后夹带第二棵树。
        if ($reader->offset !== strlen($payload)) {
            throw new QueryCacheSerializationException('Trailing callback data.');
        }
    }

    /**
     * 按类型消费一个节点，数组包装和键值对包装不消耗业务深度。
     * @param int $depth 本节点所在层级
     * @return void
     * @throws QueryCacheSerializationException 深度、节点数或字段形状错误
     * @prompt 每个递归入口先检查预算；未知标签不能退回通用 JSON 解码。
     */
    private function node(int $depth): void
    {
        // 深度限制约束递归栈，节点上限独立约束同层宽度。
        if (
            // 过深时不再读取子节点。
            $depth > $this->depthLimit
            // 即使快速计数未发现异常，也必须逐节点扣减。
            || --$this->remaining < 0
        ) {
            throw new QueryCacheSerializationException('Callback tree limit.');
        }
        $this->expect('["');
        // 截断的标签按未知类型拒绝，避免越界访问。
        $tag = $this->payload[$this->offset] ?? '';
        ++$this->offset;
        $this->expect('"');
        switch ($tag) {
            // null 只含标签，直接检查节点末尾。
            case 'n':
                break;
            // 布尔节点只允许 JSON 的两种布尔字面量。
            case 'b':
                $this->expect(',');
                $this->boolean();
                break;
            // 整数以字符串保存，共用下方单字段处理。
            case 'i':
            // 字节串编码后也只占一个文本字段。
            case 's':
            // 浮点编码使用相同的受限字符表，暂不解释内容。
            case 'f':
                $this->text();
                break;
            // 数组和对象共用有序键值对。
            case 'a':
            // 拒绝裸数字或额外包装。
            case 'o':
                $this->pairs($depth + 1);
                break;
            // 模型需校验本地类型标识、定义摘要和属性三个字段。
            case 'm':
                $this->text();
                $this->text();
                $this->expect(',');
                $this->node($depth + 1);
                break;
            // 集合种类后只接受一个成员节点。
            case 'c':
                $this->text();
                $this->expect(',');
                $this->node($depth + 1);
                break;
            // 页名与集合是独立节点，总数或下一页标志是裸字段。
            case 'p':
                $this->text();
                $this->number();
                $this->number();
                $this->expect(',');
                $this->node($depth + 1);
                // 简单分页使用布尔值，其余输入必须匹配数字形状。
                if (in_array(substr($this->payload, $this->offset + 1, 1), ['t', 'f'], true)) {
                    $this->expect(',');
                    $this->boolean();
                } else {
                    // 总数分页不允许缺失总数。
                    $this->number();
                }
                $this->expect(',');
                $this->node($depth + 1);
                break;
            // 拒绝未知协议扩展，不能推测字段长度。
            default:
                throw new QueryCacheSerializationException('Unknown callback node.');
        }
        $this->expect(']');
    }

    /**
     * 逐对读取成员，不保留前一对的内容。
     * @param int $depth 键和值共享的业务深度
     * @return void
     * @throws QueryCacheSerializationException 成员缺失、超限或分隔符错误
     * @prompt 空列表直接闭合，非空时每个逗号后必须紧跟下一对。
     */
    private function pairs(int $depth): void
    {
        $this->expect(',[');
        // 空列表没有子节点，不应消耗深度或剩余节点。
        if (substr($this->payload, $this->offset, 1) !== ']') {
            do {
                $this->expect('[');
                $this->node($depth);
                $this->expect(',');
                $this->node($depth);
                $this->expect(']');
                // 下一字符若非分隔符，交给末尾闭合检查，禁止忽略额外字段。
                if (substr($this->payload, $this->offset, 1) !== ',') {
                    break;
                }
                ++$this->offset;
            } while (true);
        }
        $this->expect(']');
    }

    /**
     * 跳过字符串字段，不复制长 Base64 数据。
     * @return void
     * @throws QueryCacheSerializationException 字段缺失或含非协议字符
     * @prompt 编码端须使用 JSON_UNESCAPED_SLASHES；业务字节不可直接写入字符串。
     */
    private function text(): void
    {
        $this->expect(',"');
        $this->offset += strspn($this->payload, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_+-/=.', $this->offset);
        $this->expect('"');
    }

    /**
     * 校验分页数字字段的词法边界。
     * @return void
     * @throws QueryCacheSerializationException 数字缺失或位数超限
     * @prompt 最终范围与正数约束需由分页语义校验处理。
     */
    private function number(): void
    {
        $this->expect(',');
        $length = strspn($this->payload, '0123456789', $this->offset);
        // 避免缺失字段或超长数字进入后续整数转换。
        if (
            // 空字段不能作零解释。
            $length === 0
            // 大于平台整数最大位数时不可能安全转换。
            || $length > strlen((string) PHP_INT_MAX)
        ) {
            throw new QueryCacheSerializationException('Invalid callback number.');
        }
        $this->offset += $length;
    }

    /**
     * 消费一个完整布尔字面量。
     * @return void
     * @throws QueryCacheSerializationException 字面量非法
     * @prompt 不接受数字或空字符串作为布尔值。
     */
    private function boolean(): void
    {
        // 首字符只选择待验证的字面量，完整匹配负责拒绝其他值。
        $this->expect(substr($this->payload, $this->offset, 1) === 't' ? 'true' : 'false');
    }

    /**
     * 仅在固定协议片段完全匹配后推进游标。
     * @param string $token 可信的协议片段
     * @return void
     * @throws QueryCacheSerializationException 输入截断或格式错误
     * @prompt 错误信息不得回显业务数据或摘要。
     */
    private function expect(string $token): void
    {
        // 截断时 substr 只返回剩余字节，严格比较自然失败。
        if (substr($this->payload, $this->offset, strlen($token)) !== $token) {
            throw new QueryCacheSerializationException('Invalid callback shape.');
        }
        $this->offset += strlen($token);
    }
}
