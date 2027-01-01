# ModelCache v3.4.0 发布说明

基线：`v3.3.0`。包名仍为 `hyperf/model-cache`，通过本 Fork 的 Composer VCS 仓库分发。安装时指定 `3.4.0`，详见 [Composer 配置](../README.md#requirements-and-installation)。

## 显式缓存闭包结果

使用 `Cacheable` 的模型新增三个实例方法。开发者指定业务 Key，闭包可执行多条只读查询、统计和组装。命中时直接恢复最终结果，跳过闭包、回源 Builder 和业务 SQL。支持标准 Hyperf 与 ORM Collection，无需先转数组。

```php
use Hyperf\Database\Model\Builder;

$load = static fn (Builder $query) => $query->where('active', 1)->get();
$key = 'public:active:v1';
$rows = $model->cacheQuery($load, $key, ttl: 60, tags: ['active']);
```

- `clearQueryCache($load, $key, ttl: 60)` 撤销旧结果后重新计算。省略标签时继承有效关联，传非空标签时替换。
- `forgetQueryCache($key)` 只删除指定结果。`forgetQueryCache(tags: ['active'])` 在调用模型的作用域内按标签删除。普通命中可以追加标签。
- 默认 TTL 为 3600 秒。`force: true` 允许缓存 `null`、空数组、空集合和空页。脏模型、已加载关联、运行时可见性变化及无法完整恢复的成员仍会使整份结果跳过缓存。

Key 必须区分租户、权限、筛选条件、页码及返回契约版本。库不会推断闭包依赖，模型写入不会自动清除结果。业务方负责每个写入入口的失效。闭包须可重复执行且无副作用；底层查询、其他连接与自定义代码仍由调用方约束。

## 配置与兼容性

`model_cache.callback_query.enabled` 默认关闭，与 `query.enabled` 独立。保留主键缓存、ORM v2 快照、`CacheableInterface` 和原有原子后端接口。升级前检查模型、Trait 和宏是否已有同名方法。

- 请求内复用需开启 `context.enabled` 并建立 `RequestScope`。跨请求复用要求作用域提供者返回空字符串。事务、sticky 与无法确认的路由绕过普通读取，拒绝刷新和删除。
- 复用 `query.store`、`query.mode` 和容量策略。PSR-16 `basic` 只支持精确 Key，不能阻止其他请求的旧加载再次写入。标签和条件发布使用 `atomic`，第三方适配器须实现 `CallbackQueryStore`。Redis 与分页包均为可选依赖。
- 同一请求按组删除后，尚未收到共享关联的旧响应只返回给原调用者。此时同作用域内其他在途读取也可能放弃本地缓存，后续读取会重新查询共享层。其他请求已经取得的副本可继续使用至请求结束或原 TTL 到期。
- 默认单条上限 1 MiB，请求累计 4 MiB，与 ORM 共用请求预算。大集合和分页的恢复开销可能超过原查询。启用前按真实负载比较延迟、内存和 SQL 次数。

## 部署与回退

1. 先保持闭包开关关闭，部署支持三个方法的版本并重启全部 Worker。确认调用模型使用受支持的标准工厂与直接连接。
2. 部署读取方、写入方、队列和定时任务的调用与失效逻辑。确认失效覆盖后再启用读取，使用新业务 Key 版本。观察 `callback_hit_context`、`callback_hit_shared`、`callback_invoked`、`callback_bypassed` 和 `callback_failed`。
3. 回退时先停用闭包缓存，移除三个方法的调用并排空旧 Worker，再降级依赖。关闭开关不会清除共享结果。重新启用前定向清理或更换业务 Key 版本，避免影响共用 namespace 的 ORM 查询。

详见 [README](../README.md)、[性能矩阵](callback-query-cache-sdd.md#817-p4-闭包性能矩阵)和[发布评审记录](callback-query-cache-sdd.md#818-p5-本地发布评审)。
