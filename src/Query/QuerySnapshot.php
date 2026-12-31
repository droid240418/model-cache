<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query;

use Hyperf\ModelCache\Exception\QueryCacheSerializationException;
use JsonException;
use stdClass;

/**
 * 保存首次水合前的字段值，不保存模型实例、事件修改或分页器中的请求信息。
 * @internal
 * @phpstan-type Attributes array<array-key,scalar|null>
 * @phpstan-type SnapshotRow array{bool,Attributes}
 * @prompt 模型事件会修改属性，不能反向序列化水合后的模型；验证二进制与空值。
 */
final class QuerySnapshot
{
    /** 载荷与范围共用版本，旧格式无法区分关联数组与普通对象。 */
    public const VERSION = 2;

    /** @var list<SnapshotRow>|null null 表示未捕获，空列表表示已确认没有记录 */
    public ?array $rows = null;

    /** 仅完整分页携带总数，零表示已统计但没有匹配行。 */
    public ?int $total = null;

    /** 无发布权或字段无法无损保存时，仍允许本次原生读取完成。 */
    public bool $cacheable = true;

    /**
     * 在模型事件运行前复制原始行，允许不含主键的局部投影。
     * @param array<array-key,mixed> $rows 数据库返回的行，按原始顺序保存
     * @return void
     * @prompt retrieved 事件可能同步修改原始值，务必在首次水合之前复制所有行；任一字段无法还原则放弃整份。
     */
    public function capture(array $rows): void
    {
        $result = [];
        foreach ($rows as $row) {
            // 自定义取行方式可能返回标量或带行为的实例，不能用普通属性表替代。
            if (
                // 数组可以保留列名与数字下标，无需实例化对象。
                ! is_array($row)
                // 仅允许原生普通对象，子类也可能有自定义水合约束。
                && (! is_object($row)
                    // 确认是对象后才能检查具体类，避免把类名写进共享协议。
                    || $row::class !== stdClass::class)
            ) {
                $this->cacheable = false;
                return;
            }
            $attributes = (array) $row;
            foreach ($attributes as $value) {
                // 资源或对象无法按标量协议还原，放弃整批回填，避免命中截断的行集。
                if (
                    // 原始空字段可以直接保留。
                    $value !== null
                    // 其他值仅允许标量，避免复放依赖对象状态。
                    && ! is_scalar($value)
                ) {
                    $this->cacheable = false;
                    return;
                }
            }
            // 首槽只记录是否需要重建普通对象，第二槽保存水合前的字段副本。
            $result[] = [is_object($row), $attributes];
        }
        $this->rows = $result;
    }

    /**
     * 为本次模型水合恢复数据库原始取行类型。
     * @return list<Attributes|stdClass> 可由模型独立修改的行集
     * @prompt 每次重新创建对象，数组按值交付，防止水合事件污染后续命中。
     */
    public function replay(): array
    {
        $rows = [];
        // 只有已捕获的快照进入复放；没有行时无需构造占位模型。
        foreach ($this->rows ?? [] as [$object, $attributes]) {
            // 仅对象行重新实例化，数组行保留自定义水合需要的下标访问方式。
            $rows[] = $object ? (object) $attributes : $attributes;
        }
        return $rows;
    }

    /**
     * 将完整行集、总数和查询校验摘要编入带内容校验的版本化载荷。
     * @param string $verification 本次查询身份的校验摘要
     * @return string 64 字符内容摘要后紧跟 JSON 正文
     * @throws JsonException 载荷无法编码为 JSON
     * @prompt 字段名和字符串可能包含非 UTF-8 字节。浮点数用单元素列表标记，避免与普通字符串混淆。
     */
    public function encode(string $verification): string
    {
        $rows = [];
        // 没有可遍历行时仍编码空列表，分页总数单独保留以区分越界空页。
        foreach ($this->rows ?? [] as [$object, $row]) {
            $fields = [];
            foreach ($row as $key => $value) {
                // 列名和字段值分别编码，保证二进制列名也能穿过 JSON。
                $fields[] = [base64_encode((string) $key), match (true) {
                    // 字符串可能含非法 UTF-8 字节，直接交给 JSON 会失败或丢失原始值。
                    is_string($value) => base64_encode($value),
                    // 用单元素列表标记双精度字节，避免十进制舍入并与普通字符串区分。
                    is_float($value) => [base64_encode(pack('E', $value))],
                    // 捕获时已排除复合值，剩余整数、布尔和 null 可保留 JSON 原生类型。
                    default => $value,
                }];
            }
            $rows[] = [$object, $fields];
        }
        // 行类型与字段一并纳入内容校验，禁止复用没有类型标记的旧快照。
        $data = json_encode([self::VERSION, $verification, $this->total, $rows], JSON_THROW_ON_ERROR);
        return hash('sha256', $data) . $data;
    }

    /**
     * 按当前查询的预期形状还原字段，任一校验失败都不得交给模型水合。
     * @param string $payload 后端返回的完整载荷
     * @param string $verification 当前查询预期的身份摘要
     * @param bool $paginated 是否必须携带非负分页总数
     * @return self 完整可复放的原始行集
     * @throws QueryCacheSerializationException 内容损坏、版本未知、身份或字段结构不匹配
     * @prompt 后端可能存在旧编码或损坏数据，先校验身份与形状，禁止由载荷指定模型类。
     */
    public static function decode(string $payload, string $verification, bool $paginated): self
    {
        $data = substr($payload, 64);
        $invalid = new QueryCacheSerializationException('Invalid query snapshot.');
        // 内容可能被截断，解析前先验证正文，不能用部分数据登记新别名。
        if (! hash_equals(hash('sha256', $data), substr($payload, 0, 64))) {
            throw $invalid;
        }
        // 保留 JSON 对象与列表的区别。只有 paginate 允许整数总数，简单分页依赖额外的探测行。
        $decoded = json_decode($data, false, 10);
        // 版本、查询身份及分页方式必须同时匹配，防止将其他查询的行或总数交给当前模型。
        if (
            // 先要求列表结构，避免将 JSON 对象当作位置数组。
            ! is_array($decoded)
            // 四个槽位缺一不可，也不接受未知扩展字段。
            || count($decoded) !== 4
            // 拒绝按当前协议解释其他版本。
            || $decoded[0] !== self::VERSION
            // 核对完整查询身份，避免定位指纹相同时串读。
            || $decoded[1] !== $verification
            // 完整分页需要整数总数，其他入口必须保留空槽。
            || ($paginated ? ! is_int($decoded[2])
                // 分页总数允许零，负数表示载荷损坏。
                || $decoded[2] < 0 : $decoded[2] !== null)
            // 行集必须能逐行还原，空列表仍是有效结果。
            || ! is_array($decoded[3])
        ) {
            throw $invalid;
        }
        $snapshot = new self();
        $snapshot->total = $decoded[2];
        $snapshot->rows = [];
        foreach ($decoded[3] as $record) {
            // 行类型只能是二选一标记，绝不从共享载荷解析类名。
            if (
                // JSON 对象没有可依赖的位置契约。
                ! is_array($record)
                // 每行恰好包含类型和有序字段列表。
                || count($record) !== 2
                // 字符串和整数不能按真假值隐式解释为对象标记。
                || ! is_bool($record[0])
                // 空投影也要显式携带字段列表，不能跳过字段校验。
                || ! is_array($record[1])
            ) {
                throw $invalid;
            }
            [$object, $fields] = $record;
            $row = [];
            foreach ($fields as $field) {
                // 按解码后的 PHP 数组键检查重复列，包括已经写入 null 的列，不能静默覆盖。
                if (
                    // 字段采用有序键值对，先排除非列表数据。
                    ! is_array($field)
                    // 必须恰有列名和值两个位置，避免缺项或额外字段。
                    || count($field) !== 2
                    // 列名编码必须是文本才能进行严格解码。
                    || ! is_string($field[0])
                    // 解码失败不能退化为空列名，成功时保留原始字节供查重。
                    || ($key = base64_decode($field[0], true)) === false
                    // 重复列会覆盖先前属性，即使前值为 null 也要拒绝。
                    || array_key_exists($key, $row)
                ) {
                    throw $invalid;
                }
                $value = $field[1];
                // 字符串通道保存原始字节，不能按数字或布尔值推断字段类型。
                if (is_string($value)) {
                    $value = base64_decode($value, true);
                    // 严格解码失败与合法空字符串不同，不能把损坏字段水合为 false。
                    if ($value === false) {
                        throw $invalid;
                    }
                } elseif (
                    // 数组是浮点数的专用封装，其他标量另行还原。
                    is_array($value)
                    // 封装只允许一个编码值，避免丢弃额外元素。
                    && count($value) === 1
                    // 确认首项为文本后才可交给解码器。
                    && is_string($value[0])
                ) {
                    // E 格式恰好占八字节；拒绝截断或附带多余数据的浮点字段。
                    $bytes = base64_decode($value[0], true);
                    // 长度错误时禁止 unpack，避免静默忽略多余字节或产生不完整数值。
                    if (
                        // 无法解码时立即拒绝，避免对失败值求长度。
                        $bytes === false
                        // 双精度浮点必须恰好占八个字节才能还原。
                        || strlen($bytes) !== 8
                    ) {
                        throw $invalid;
                    }
                    $value = unpack('E', $bytes)[1];
                } elseif (
                    // 空字段无需解码。
                    $value !== null
                    // 布尔值保留原类型，不能转成整数。
                    && ! is_bool($value)
                    // 整数也可原样复用，其余未识别形态必须拒绝。
                    && ! is_int($value)
                ) {
                    // 其他结构没有对应编码分支；原生 JSON 浮点数也不能绕过双精度格式校验。
                    throw $invalid;
                }
                $row[$key] = $value;
            }
            $snapshot->rows[] = [$object, $row];
        }
        return $snapshot;
    }
}
