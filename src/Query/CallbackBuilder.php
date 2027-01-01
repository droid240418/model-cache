<?php

declare(strict_types=1);

namespace Hyperf\ModelCache\Query;

use Hyperf\Database\Model\Model;
use Hyperf\Database\Query\Builder as QueryBuilder;
use LogicException;
use stdClass;
use Throwable;

/**
 * 闭包回源的只读构造器，直接方法、动态转发和克隆共用拒绝状态。
 * @internal
 * @template TModel of Model
 * @extends QueryCacheBuilder<TModel>
 * @prompt 独立创建的其他查询及底层连接不受此构造器约束。
 */
final class CallbackBuilder extends QueryCacheBuilder
{
    private readonly stdClass $state;

    /**
     * 让同一闭包的所有克隆共享一次拒绝记录。
     * @param QueryBuilder $query 模型工厂创建的底层查询
     * @param TModel $model 提供表名和水合类型的模型
     * @return void
     * @prompt 克隆只应复制查询条件，不能让捕获异常的闭包重新取得发布资格。
     */
    public function __construct(QueryBuilder $query, Model $model)
    {
        parent::__construct($query);
        // PHP 浅克隆保留同一计数对象，其他回源各自从零开始。
        $this->state = (object) ['rejections' => 0];
        $this->setModel($model);
    }

    /**
     * 从原始构造器观察克隆或宏产生的拒绝信号。
     * @return int 本次回源累计拒绝次数，非零即失去发布资格
     * @prompt 必须读取原始构造器的标记，避免仅检查克隆自身造成误判。
     */
    public function rejections(): int
    {
        return $this->state->rejections;
    }

    /**
     * 在底层收到写库或锁选项之前拒绝转发。
     * @param string $name ORM 动态方法名
     * @param array $arguments 传给原生读取或宏的参数
     * @return mixed 原生转发结果
     * @throws LogicException 尝试转发写入或锁定操作
     * @throws Throwable 上游宏或查询执行失败
     * @prompt 动态方法保留调用方大小写，必须在分派前规范化比较。
     */
    public function __call(string $name, array $arguments): mixed
    {
        // 防止通过大小写变化绕开动态转发检查。
        if (in_array(strtolower($name), [
            'lock', 'lockforupdate', 'sharedlock', 'usewritepdo', 'truncate', 'upsert',
            'insert', 'insertgetid', 'insertusing', 'insertorignore', 'insertorignoreusing', 'updateorinsert',
            'incrementeach', 'decrementeach', 'restore', 'restoreorcreate', 'createorrestore',
            // 显式调用 __call 会跳过同名模型方法，直接分派到底层查询。
            'update', 'delete', 'increment', 'decrement',
        ], true)) {
            $this->reject();
        }
        return parent::__call($name, $arguments);
    }

    /**
     * 禁止替换已核对路由的底层查询。
     * @param QueryBuilder $query 外部提供的查询，可能指向其他连接
     * @return never 始终拒绝
     * @throws LogicException 尝试改变已验证的读取路径
     * @prompt 即使新连接相同，替换后的查询也可能携带写路由或锁。
     */
    public function setQuery($query): never
    {
        $this->reject();
    }

    /**
     * 阻止直接更新。
     * @param array $values 不可写入的列
     * @return never 始终拒绝
     * @throws LogicException 闭包尝试修改行
     * @prompt update 已由父类声明，不会进入动态转发。
     */
    public function update(array $values): never
    {
        $this->reject();
    }

    /**
     * 在模型删除回调之前阻止删除。
     * @return never 始终拒绝
     * @throws LogicException 闭包尝试删除行
     * @prompt 删除回调本身就可能产生副作用。
     */
    public function delete(): never
    {
        $this->reject();
    }

    /**
     * 在 ORM 构造增量表达式之前拒绝修改。
     * @param string $column 计数字段
     * @param int|float $amount 增量
     * @param array $extra 附加列
     * @return never 始终拒绝
     * @throws LogicException 闭包尝试修改计数
     * @prompt 增量写入不一定经由模型 update 方法。
     */
    public function increment($column, $amount = 1, array $extra = []): never
    {
        $this->reject();
    }

    /**
     * 在存在性探测前拦截可能创建记录的读取。
     * @param array $attributes 匹配条件
     * @param array $values 新行属性
     * @return never 始终拒绝
     * @throws LogicException 闭包尝试按需写入
     * @prompt 已有匹配行也不能把可能写入的方法当成只读。
     */
    public function firstOrCreate(array $attributes, array $values = []): never
    {
        $this->reject();
    }

    /**
     * 在 ORM 保存新实例之前拒绝创建。
     * @param array $attributes 待创建的属性
     * @return never 始终拒绝
     * @throws LogicException 创建记录违反只读约束
     * @prompt 新实例保存会使用独立查询，必须在分派前阻止。
     */
    public function create(array $attributes = []): never
    {
        $this->reject();
    }

    /**
     * 阻止绕过批量赋值保护的创建操作。
     * @param array $attributes 待强制赋值的属性
     * @return never 始终拒绝
     * @throws LogicException 强制创建违反只读约束
     * @prompt 在框架临时修改赋值保护之前拒绝。
     */
    public function forceCreate(array $attributes): never
    {
        $this->reject();
    }

    /**
     * 拒绝先插入再处理唯一冲突的操作。
     * @param array $attributes 唯一匹配条件
     * @param array $values 其他待写字段
     * @return never 始终拒绝
     * @throws LogicException 首次尝试就可能写入
     * @prompt 不得进入父类保存点和冲突恢复逻辑。
     */
    public function createOrFirst(array $attributes = [], array $values = []): never
    {
        $this->reject();
    }

    /**
     * 拒绝根据存在性选择更新或插入。
     * @param array $attributes 目标条件
     * @param array $values 变更字段
     * @return never 始终拒绝
     * @throws LogicException 两个分支均可能写入
     * @prompt 在存在性查询之前拒绝，不能依赖后续写入路径。
     */
    public function updateOrCreate(array $attributes, array $values = []): never
    {
        $this->reject();
    }

    /**
     * 拒绝创建计数行或对已有行递增。
     * @param array $attributes 匹配条件
     * @param string $column 计数列
     * @param float|int $default 初始值
     * @param float|int $step 递增步长
     * @param array $extra 附加字段
     * @return never 始终拒绝
     * @throws LogicException 计数变更违反只读约束
     * @prompt 模型实例上的增量操作可能离开当前 Builder。
     */
    public function incrementOrCreate(array $attributes, string $column = 'count', float|int $default = 1, float|int $step = 1, array $extra = []): never
    {
        $this->reject();
    }

    /**
     * 拒绝递减表达式写入。
     * @param string $column 计数列
     * @param float|int $amount 递减量
     * @param array $extra 附加字段
     * @return never 始终拒绝
     * @throws LogicException 递减违反只读约束
     * @prompt 父类可能直接在底层查询执行递减。
     */
    public function decrement($column, $amount = 1, array $extra = []): never
    {
        $this->reject();
    }

    /**
     * 拒绝物理删除。
     * @return never 始终拒绝
     * @throws LogicException 强制删除违反只读约束
     * @prompt 此入口绕过模型删除回调，须独立拦截。
     */
    public function forceDelete(): never
    {
        $this->reject();
    }

    /**
     * 拒绝更新时间戳。
     * @param string|null $column 指定字段，空值沿用模型时间戳列
     * @return never 始终拒绝
     * @throws LogicException 更新时间戳违反只读约束
     * @prompt 即使当前模型禁用了时间戳也保持统一拒绝行为。
     */
    public function touch(?string $column = null): never
    {
        $this->reject();
    }

    /**
     * 先撤销本次回源资格，再向用户代码报告错误。
     * @return never 不执行原始 SQL
     * @throws LogicException 触发只读保护
     * @prompt 用户代码可能自行捕获异常，发布前须再检查标记。
     */
    private function reject(): never
    {
        ++$this->state->rejections;
        throw new LogicException('Query cache callbacks are read-only.');
    }
}
