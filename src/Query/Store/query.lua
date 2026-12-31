-- KEYS[1] 为隔离范围 Hash；ARGV 依次为操作、目标 JSON、操作参数 JSON 和发布载荷。
-- m/d/a/t 分别保存元数据、快照、名称归属和标签版本，各字段使用独立截止时间。
-- acquire 返回 load、busy、hit 或只读 candidate（代次令牌、待校验载荷）。
-- load 携带名称和标签版本映射；hit 另带剩余毫秒数和原始载荷。冲突及超限返回错误标识。
-- publish 返回发布状态；forget 精确删除成功时附实际指纹；release 幂等返回 released。
-- 所有字段属于同一个槽。一次脚本内共用 Redis 时间，避免各客户端时钟差影响到期判断。
local key, op = KEYS[1], ARGV[1]
local q, a, payload = cjson.decode(ARGV[2]), cjson.decode(ARGV[3]), ARGV[4]
-- JSON null 在 Lua 中是真值。还原缺省指纹和名称，避免纯标签删除误入精确删除路径。
local id = q.fingerprint ~= cjson.null
    -- 精确定位时保留客户端已验证的完整指纹。
    and q.fingerprint
    -- 只给名称或标签时不构造占位指纹。
    or nil
-- 匿名读取没有名称归属，不能为 null 占用别名字段。
local name = q.name ~= cjson.null
    -- 仅显式名称参与独占性检查。
    and q.name
    -- 缺省名称允许直接走指纹路径。
    or nil
local time = redis.call('TIME')
local now = time[1] * 1000 + math.floor(time[2] / 1000)

local function get(field)
    return redis.call('HGET', key, field)
end

local function read(f)
    -- 预留也有元数据和空载荷。只剩载荷意味着状态损坏，不允许当作冷读覆盖。
    local raw = get('m:' .. f)
    -- 元数据与载荷都不存在才能按缺键处理，孤立载荷必须阻止后续写入。
    if not raw then
        assert(not get('d:' .. f), 'incomplete metadata')
        return nil
    end
    local m = cjson.decode(raw)
    -- 复用或接管前核对身份、期限和状态字段，拒绝把残缺记录解释为有效许可。
    assert(m.id == f
        -- 早于当前毫秒的记录不应仍可读取；相等时还要核实字段实际期限。
        and m.untilMs >= now
        -- 发布和释放都需用令牌区分加载者。
        and m.token
        -- 匿名记录也应带空映射，缺字段无法核对反向索引。
        and m.names
        -- 缺失版本表不能推断为从未分组。
        and m.tags
        -- 拒绝把字符串形式的假值当成加载中。
        and type(m.loading) == 'boolean'
        -- 定位指纹之外还需独立的查询身份校验值。
        and m.verification, 'invalid metadata')
    -- Redis 在截止毫秒仍可能返回零寿命字段，既不能复放，也不能允许旧令牌继续发布。
    if m.untilMs == now then
        local deadlines = redis.call('HPEXPIRETIME', key, 'FIELDS', 2, 'm:' .. f, 'd:' .. f)
        -- 必须同时确认物理期限，避免把篡改的逻辑截止时间当作正常过期。
        assert(deadlines[1] == now
            -- 空占位与已发布载荷都应和元数据同时失效。
            and deadlines[2] == now, 'invalid expiry')
        return nil
    end
    return m
end

local function valid(tags)
    -- 任意分组的版本消失或变化，都会使整个结果及其名称归属失效。
    for tag, version in pairs(tags) do
        -- 任一版本不符就停止检查，同一条目无需等所有标签同时失效。
        if get('t:' .. tag) ~= version then return false end
    end
    return true
end

local function binding(n)
    -- 名称值由固定长度指纹和绑定代次组成。双向核对后才能把该名称视为有效占用。
    local ref = get('a:' .. n)
    -- 未登记名称可以分配，不向下读取不存在的指纹。
    if not ref then return nil end
    local m = read(string.sub(ref, 1, 32))
    -- 截止毫秒内旧名称可能仍可读，而原指纹已经取得不含该名称的新许可。
    if not m
        -- 新一代可能只继承本次显式指定的名称。
        or not m.names[n]
        -- 同名绑定也必须核对代次，不能把旧索引指向新持有者。
        or ref ~= m.id .. m.names[n] then
        -- 只有恰好到期的索引允许按缺失处理，未到期的断链仍然拒绝写入。
        assert(redis.call('HPEXPIRETIME', key, 'FIELDS', 1, 'a:' .. n)[1] == now, 'incomplete binding')
        return nil
    end
    -- 标签已经失效的条目不再享有名称独占权，即使物理字段尚未到期。
    if valid(m.tags) then return m end
end

local function checkNames(m)
    for n, generation in pairs(m.names) do
        assert(get('a:' .. n) == m.id .. generation, 'missing binding')
    end
end

local function remove(m)
    -- 失效条目的别名可能已改绑，删除前逐个比对代次。共享标签版本由其他条目继续使用。
    local fields = {'m:' .. m.id, 'd:' .. m.id}
    for n, generation in pairs(m.names) do
        -- 其他查询可能已复用同名字段，只有指纹和代次都吻合才把别名加入删除清单。
        if get('a:' .. n) == m.id .. generation then table.insert(fields, 'a:' .. n) end
    end
    redis.call('HDEL', key, unpack(fields))
end

-- 删除可能只指定标签或名称，必须在按指纹读取之前完成分流。
if op == 'forget' then
    -- 缺少精确目标时才允许改变整组版本，避免扩大带名称的删除范围。
    if not name
        -- 已给出指纹时标签只过滤目标，不能推进分组版本。
        and not id then
        -- 按并集删除版本即可使旧成员失效。后续登记生成新版本，不会使历史快照重新生效。
        local fields = {}
        for _, tag in ipairs(q.tags) do table.insert(fields, 't:' .. tag) end
        redis.call('HDEL', key, unpack(fields))
        return {'TagsInvalidated'}
    end
    local m
    -- 名称需解析当前归属，已知指纹可直接取元数据，两条路径共用后续过滤。
    if name then m = binding(name) else m = read(id) end
    -- 逻辑失效与已过期都视为不存在，不能清掉后来重新登记的关联。
    if not m
        -- 仅对仍有元数据的记录检查分组是否已逻辑失效。
        or not valid(m.tags) then return {'Absent'} end
    checkNames(m)
    -- 没有标签限制时直接删除精确目标，无需额外匹配。
    if #q.tags > 0 then
        -- 同时给出精确目标时，标签只决定是否删除这一条，不修改分组版本。
        local matched = false
        -- 过滤按并集判断，命中一个标签即可，不要求包含全部标签。
        for _, tag in ipairs(q.tags) do if m.tags[tag] then matched = true end end
        -- 目标仍然有效，单独报告过滤未匹配，保留快照和全部索引。
        if not matched then return {'FilterMismatch'} end
    end
    remove(m)
    return {'Deleted', m.id}
end

local m = read(id)
-- 释放只回收加载占位，即使调用方未收到发布响应也不撤销已经提交的结果。
if op == 'release' then
    -- 发布响应丢失时客户端仍可能清理。已发布结果和刷新接管者都不属于旧预留。
    if m
        -- 已经提交的载荷不能因发布回复丢失而被释放。
        and m.loading
        -- 刷新会换发令牌，旧任务不得删除接管者的占位。
        and m.token == a.token then remove(m) end
    return {'released'}
end

local function count(map)
    local size = 0
    for _ in pairs(map) do size = size + 1 end
    return size
end

-- Lua 异常不会回滚已写入字段。先组装和检查本次提交，再用一次 HSETEX 写入相同截止时间。
local function commit(state, data)
    local meta = cjson.encode(state)
    -- 加载占位尚无结果，发布或补登记时才将最终元数据和载荷合并核算。
    if not state.loading
        -- 将补登记产生的元数据增量也计入同一条结果的预算。
        and #meta + #data > q.maxBytes then return false end
    local fields = {'m:' .. id, meta, 'd:' .. id, data}
    for n, generation in pairs(state.names) do
        table.insert(fields, 'a:' .. n)
        table.insert(fields, id .. generation)
    end
    local deadline = string.format('%.0f', state.untilMs)
    for tag, version in pairs(state.tags) do
        local field = 't:' .. tag
        local expires = redis.call('HPEXPIRETIME', key, 'FIELDS', 1, field)[1]
        -- 标签可由不同 TTL 的查询共享，短租期不能缩短其他有效成员依赖的版本寿命。
        if expires < state.untilMs then
            table.insert(fields, field)
            table.insert(fields, version)
        end
    end
    assert(redis.call('HSETEX', key, 'PXAT', deadline, 'FIELDS', #fields / 2, unpack(fields)) == 1)
    return true
end

-- 回源发生在脚本外，发布前必须重验预留时看到的每项关联。
if op == 'publish' then
    -- 先报告异指纹冲突，再区分同指纹重绑、删组和许可丢失。令牌消失本身不能证明租期耗尽。
    local changed = false
    for n, generation in pairs(a.bindings) do
        local owner = binding(n)
        -- 名称已归属另一查询时必须向调用方报告冲突，不能只静默丢弃旧结果。
        if owner
            -- 仅跨指纹争用需要向调用者报告名称冲突。
            and owner.id ~= id then return {'KeyConflict'} end
        -- 同指纹重新登记也可能已经换代，旧许可不能覆盖新关联。
        if owner
            -- 同指纹的后继绑定也不能用旧许可覆盖。
            and owner.names[n] ~= generation then changed = true end
        -- 原许可仍在却丢了别名字段，禁止通过旧发布动作重建它。
        if not owner
            -- 整条记录消失由后面的撤权分支处理。
            and m
            -- 仅核对本次预留对应的索引完整性。
            and m.token == a.token
            -- 标签失效可能使逻辑归属为空，物理字段也消失才算绑定丢失。
            and not get('a:' .. n) then changed = true end
    end
    -- 先遍历完全部名称再报告换代，避免遮蔽后续更明确的异指纹冲突。
    if changed then return {'BindingChanged'} end
    -- 回源期间任一分组失效都撤销本次发布，防止旧数据重新加入新组。
    if not valid(a.versions) then return {'TagInvalidated'} end
    -- 占位消失、已经提交或被刷新接管时，当前调用都不再拥有写入权。
    if not m
        -- 发布已经完成时不允许重复提交延长期限。
        or not m.loading
        -- 其他加载者取得许可后，当前结果只能返回给原调用方。
        or m.token ~= a.token then return {'Superseded'} end
    checkNames(m)
    -- 发布目标必须与预留时的完整查询身份一致。
    assert(m.verification == q.verification
        -- 还需复核存储中实际登记的标签版本，不能只信调用参数。
        and valid(m.tags))
    m.loading = false
    m.checksum = redis.sha1hex(payload)
    -- 从成功发布这一步开始计算结果寿命，加载耗时仅消耗预留租期。
    m.untilMs = now + a.ttl * 1000
    -- 超限时没有写入结果，不能向请求层返回发布成功。
    if not commit(m, payload) then return {'CapacityExceeded'} end
    return {'Published'}
end

assert(op == 'acquire')
-- 匿名查询无需检查名称，显式名称先查有效归属再考虑刷新。
local owner = name
    -- 缺省名称时避免执行额外的反向索引查询。
    and binding(name)
-- 冲突必须在清理和预留之前返回，保留旧快照及加载许可。
if owner
    -- 同一指纹重复使用名称属于正常命中。
    and owner.id ~= id then return {'conflict'} end
local stale
-- 旧分组已失效时不继承任何关联，延后清理到新请求通过身份和数量检查之后。
if m
    -- 任一分组换代都要放弃该记录的全部旧关联。
    and not valid(m.tags) then stale = m; m = nil end
-- 已有条目必须验证完整身份，不能只按较短的定位指纹认定命中。
if m then
    assert(m.verification == q.verification, 'identity mismatch')
    checkNames(m)
    -- 普通读等待在途加载，显式刷新可以在后续校验通过后换发许可。
    if not a.refresh
        -- 只有占位仍在加载时需要等待，已发布的内容可直接读取。
        and m.loading then return {'busy'} end
end
-- 校验窗口内若原快照已消失或被刷新，交给上层按原等待期限重试，不沿用旧校验结果。
if a.validatedToken
    -- 两阶段之间发生删除时，旧校验不能授权新的登记。
    and (not m
        -- 即使载荷完全相同也要排除刷新换代。
        or m.token ~= a.validatedToken) then return {'busy'} end
-- 刷新可继承关联，但不可复放旧载荷。
local hit = m
    -- 刷新必须进入后面的新许可分配流程。
    and not a.refresh
-- 有效条目保留现有名称，冷读从空映射开始。
local names = m
    -- 保留已有别名的代次，以便核对迟到的写入。
    and m.names
    -- 首次加载没有可继承的绑定。
    or {}
-- 默认继承已确认的标签版本，缺少旧条目时不恢复已失效的标签。
local tags = m
    -- 原分组版本决定回源期间的失效是否生效。
    and m.tags
    -- 冷读只接收本次明确指定的分组。
    or {}
-- 刷新传入非空分组时替换；空分组继承。普通命中始终追加，不能丢失先提交的并发登记。
if a.refresh
    -- 空列表表示继承，只有明确的新分组才清掉旧集合。
    and #q.tags > 0 then tags = {} end
local dirty = false
-- 只有新增名称才分配代次，重复命中不能改变已有绑定。
if name
    -- 重复登记不应触发二次校验和元数据写入。
    and not names[name] then names[name] = a.token; dirty = true end
for _, tag in ipairs(q.tags) do
    -- 新成员共享当前标签版本，首次登记才创建版本，重复标签不触发额外写入。
    if not tags[tag] then
        tags[tag] = get('t:' .. tag)
            -- 版本不存在时使用本次随机令牌开启新代，旧成员不会复活。
            or a.token
        dirty = true
    end
end
-- 逐项检查合并后的名称总数，防止多次补登记绕过配额。
if count(names) > q.maxAliases then return {'max_aliases'} end
-- 标签单独计费，超限时不得提交前面暂存的名称变更。
if count(tags) > q.maxTags then return {'max_tags'} end
-- 热读只允许补关联，复用原有期限；冷读在下方建立新的加载租期。
if hit then
    local data = get('d:' .. id)
    -- 先确认载荷存在且内容完整，不能给损坏的快照登记新名称。
    assert(data
        -- 空串专用于加载占位，不能当作已编码的空集合。
        and #data > 0
        -- 核对载荷与当前元数据是否仍为同一次写入。
        and redis.sha1hex(data) == m.checksum, 'invalid snapshot')
    -- 字节校验无法识别旧编码。首轮不落盘；第二轮基于最新名称和标签取并集，保留原期限。
    if dirty
        -- 尚未经客户端解码验证时只能返回候选，不修改索引。
        and not a.validatedToken then return {'candidate', m.token, data} end
    -- 只有确有变更才提交，超出容量必须拒绝而不能返回未登记的命中。
    if dirty
        -- 稳定命中跳过写入；补登记失败需告知上层旧记录仍有效。
        and not commit(m, data) then return {'metadata_capacity'} end
    return {'hit', cjson.encode(names), cjson.encode(tags), m.untilMs - now, data}
end
local nextState = {id=id, verification=q.verification, token=a.token, loading=true,
    names=names, tags=tags, untilMs=now + a.leaseMs}
-- 新令牌接管加载权，空载荷覆盖旧结果。后续回源失败只能释放该预留，不能复活旧值。
if stale then remove(stale) end
commit(nextState, '')
return {'load', cjson.encode(names), cjson.encode(tags)}
