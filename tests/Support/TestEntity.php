<?php

declare(strict_types=1);

namespace HyperfTest\ModelCache\Support;

use Hyperf\DbConnection\Model\Model;
use Hyperf\ModelCache\Cacheable;
use Hyperf\ModelCache\CacheableInterface;

/**
 * 将隔离表接入模型主键与查询缓存测试。
 * @phpstan-consistent-constructor
 * @property int $id
 * @property string $name
 * @property int|null $amount
 * @property string|null $secret
 * @property string|null $payload
 * @property string|null $updated_at
 * @prompt 保持表结构与 Fixture 一致，避免时间戳干扰查询统计。
 */
class TestEntity extends Model implements CacheableInterface
{
    use Cacheable;
    protected ?string $table = 'mc_entities';
    protected array $guarded = [];
    public bool $timestamps = false;
}
