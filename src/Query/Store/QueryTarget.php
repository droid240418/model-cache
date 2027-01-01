<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query\Store;

use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use Hyperf\ModelCache\Query\QuerySnapshot;

/**
 * 将查询身份、关联和容量限制传递给原子后端。
 * Names and tags are opaque digests, never user input.
 * @prompt 补登记前校验候选载荷，损坏或未知版本不能占用新名称。
 */
final readonly class QueryTarget
{
    /**
     * 将查询身份、结构和容量约束传递到原子存储边界。
     * @param string $scope 隔离范围摘要
     * @param string $fingerprint 查询定位摘要
     * @param string $verification 独立校验查询身份的摘要
     * @param string|null $name 本次请求的名称摘要，匿名时为空
     * @param list<string> $tags 去重后的标签摘要
     * @param int $maxAliases 单个指纹允许的名称数
     * @param int $maxTags 单个指纹允许的标签数
     * @param int $maxBytes 单条快照的字节上限
     * @param bool $paginated 是否必须包含分页总数，仅 paginate 为真
     * @param RegistrationValidator|null $validator 可信调用端指定的候选协议，缺省沿用 ORM v2
     * @return void
     * @prompt 名称和标签已经过摘要处理；登记前要用验证信息确认旧载荷能按本次分页形状读取。
     */
    public function __construct(
        public string $scope,
        public string $fingerprint,
        public string $verification,
        public ?string $name,
        public array $tags,
        public int $maxAliases,
        public int $maxTags,
        public int $maxBytes,
        public bool $paginated = false,
        private ?RegistrationValidator $validator = null,
    ) {
    }

    /**
     * 补登记前按本次读取的规则验证候选载荷，避免给不可读快照分配名称。
     * @param string $payload 后端读取的原始快照
     * @return void
     * @throws QueryCacheSerializationException 载荷超限、身份不匹配或格式不受支持
     * @prompt 未知编码不能抢占新名称；解码失败时检查后端元数据没有变化。
     */
    public function validateRegistration(string $payload): void
    {
        // 超限载荷不能参与补登记，解码前先拒绝以免占用名称和额外内存。
        if (strlen($payload) > $this->maxBytes) {
            throw new QueryCacheSerializationException('Oversized query snapshot.');
        }
        // 只有调用端显式选择其他协议时才切换；校验失败不能退回 ORM 解码。
        if ($this->validator !== null) {
            $this->validator->validate($payload, $this->verification);
            return;
        }
        QuerySnapshot::decode($payload, $this->verification, $this->paginated);
    }
}
