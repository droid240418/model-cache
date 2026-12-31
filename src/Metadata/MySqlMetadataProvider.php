<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Metadata;

use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Model;
use Hyperf\ModelCache\Contract\CompleteRowMetadataProvider;
use LogicException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use TypeError;

/**
 * 从 MySQL 系统表读取并按连接与表缓存完整列清单。
 * @prompt 显式列清单要覆盖不可见列，结构变更后清空旧元数据。
 */
final class MySqlMetadataProvider implements CompleteRowMetadataProvider
{
    private array $cache = [];
    /**
     * 清除进程内保存的物理列清单，后续读取重新查询。
     * @return void
     * @prompt 迁移改变表结构后同一 Worker 可能仍缓存旧列；清理后首次访问应重新查系统表。
     */
    public function clear(): void
    {
        $this->cache = [];
    }
    /**
     * 取得完整实体回源所需的物理列名。
     * @param Model $model 提供表名、主键及连接信息的模型
     * @return list<string> 包含主键的列清单
     * @throws LogicException 连接、列清单或属性类型不满足完整行要求
     * @throws QueryException 数据库执行模型查询失败
     * @throws NotFoundExceptionInterface 容器缺少所需的服务定义
     * @throws ContainerExceptionInterface 容器无法构建已注册的服务
     * @throws TypeError 应用尚未安装全局容器
     * @prompt SELECT * 可能遗漏不可见列。按真实物理列回源，并验证结果包含主键。
     */
    public function columns(Model $model): array
    {
        $connection = $model->getConnection();
        $config = ModelConnection::config($model);
        // 下方使用 MySQL 的系统表，其他驱动必须提供匹配的元数据实现。
        if (($config['driver'] ?? null) !== 'mysql') {
            throw new \LogicException('Configure a complete-row metadata provider for this backend.');
        }
        // 系统表使用真实表名，先补连接前缀，未配置时直接沿用模型表名。
        $table = (string) ($config['prefix'] ?? '') . $model->getTable();
        // 将连接配置和物理表名一同编码再取摘要，避免同名表在不同数据库之间串用列清单。
        $key = hash('sha256', serialize([$config, $table]));
        // 仅首次访问该连接下的物理表时读取系统列清单，后续批次复用已验证结果。
        if (! isset($this->cache[$key])) {
            $rows = $connection->select('SELECT COLUMN_NAME AS column_name FROM information_schema.columns WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table], false);
            $columns = array_map(static fn ($row) => ((array) $row)['column_name'], $rows);
            // 空清单或缺少主键都无法把结果映射回输入 ID，不能保存为可用元数据。
            if (
                // 没有查到物理列时无法证明任何快照完整。
                ! $columns
                // 主键缺失时无法将回源结果映射到请求 ID。
                || ! in_array($model->getKeyName(), $columns, true)
            ) {
                throw new \LogicException('Complete row metadata is missing the entity primary key.');
            }
            $this->cache[$key] = $columns;
        }
        return $this->cache[$key];
    }
}
