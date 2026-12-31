<?php

declare(strict_types=1);

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\ParserFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

// 使用依赖支持的最新语法解析脚本和测试，避免按文本误认字符串内的分支。
$parser = (new ParserFactory())->createForNewestSupportedVersion();
$files = $total = $missing = 0;
$groups = $conditions = $unexplained = 0;
$continuations = 0;
// 未提供命令行参数时执行完整扫描，避免默认跳过语句检查。
$conditionsOnly = in_array('--conditions-only', $argv ?? [], true);
$operators = [T_BOOLEAN_AND, T_BOOLEAN_OR, T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR];
foreach (['src', 'tests', 'bin', 'publish'] as $directory) {
    $root = dirname(__DIR__) . '/' . $directory;
    // 遍历每个根目录的所有层级，确保深层适配器和测试替身也进入统计。
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
        // 只解析本库 PHP 源文件，避免把目录、Lua 与部署脚本当成 PHP 文本。
        if (
            // 目录等非文件条目没有可分析的源码。
            ! $file->isFile()
            // 仅对 PHP 文件构建语法树，其他语言交由各自的检查工具。
            || $file->getExtension() !== 'php'
        ) {
            continue;
        }
        ++$files;
        // 保留源码行边界，便于把语法节点对应到实际注释位置。
        $lines = file($file->getPathname());
        $source = implode('', $lines);
        // 词法令牌保留外层括号和运算符位置，字符串中的 &&、|| 不会被当作条件。
        $tokens = PhpToken::tokenize($source, TOKEN_PARSE);
        $checks = [];
        foreach ($tokens as $offset => $token) {
            // if 以外的返回值、赋值、回调和 match 也可能短路。首项由语句检查覆盖，续项按令牌单独核对。
            if ($token->is($operators)) {
                // 外层判断先于内部运算符出现，已登记的位置无需再计为其他表达式。
                if (! isset($checks[$offset])) {
                    $checks[$offset] = 'continuation';
                    ++$continuations;
                }
                continue;
            }
            // 单独定位每个判断，不能让整个语句共用的说明抵扣子条件。
            if (! $token->is([T_IF, T_ELSEIF])) {
                continue;
            }
            $depth = 0;
            $parts = [];
            for ($i = $offset + 1; ; ++$i) {
                $part = $tokens[$i];
                // 跳过注释和空白，首项从外层左括号之后的第一个有效令牌开始。
                if ($part->isIgnorable()) {
                    continue;
                }
                // 首项也可能以分组括号开头，必须在增加深度前记录它。
                if (
                    // 排除 if 自身的左括号。
                    $depth > 0
                    // 首项只记一次，其余各项从逻辑运算符开始。
                    && ! $parts
                ) {
                    $parts[] = $i;
                }
                // 只统计语法括号，跳过调用参数、子分组内成对的括号。
                if ($part->is('(')) {
                    ++$depth;
                } elseif ($part->is(')')) {
                    // 只有回到判断外层才结束本组，避免漏掉嵌套判断后的条件。
                    if (--$depth === 0) {
                        break;
                    }
                } elseif ($part->is($operators)) {
                    // 每个运算符单独保留，即使多个条件挤在同一行也不能合并。
                    $parts[] = $i;
                }
            }
            // 单条件继续沿用普通分支说明，不额外要求括号内注释。
            if (count($parts) < 2) {
                continue;
            }
            ++$groups;
            foreach ($parts as $position) {
                $checks[$position] = 'condition';
                ++$conditions;
            }
        }
        foreach ($checks as $position => $reason) {
            $line = $tokens[$position]->line;
            // 运算符和首项必须另起一行，上一行必须是独立中文说明。
            if (
                // 同一行前方已有代码时，上一项的注释不能复用。
                ! $tokens[$position - 1]->is(T_WHITESPACE)
                // 直接核对令牌间的换行，防止同一行重复的运算符共用一条说明。
                || ! str_contains($tokens[$position - 1]->text, "\n")
                // 缺少紧邻说明时按该项行号报告，便于直接修正嵌套条件。
                || ! preg_match('~^\h*//.*\p{Han}~u', $lines[$line - 2] ?? '')
            ) {
                ++$unexplained;
                // 只输出库内相对路径和位置，避免打印可能包含敏感值的条件正文。
                printf("%s:%d %s\n", substr($file->getPathname(), strlen(dirname(__DIR__)) + 1), $line, $reason);
            }
        }
        // 独立门禁只核对复合判断；默认运行还要继续检查所有语句。
        if ($conditionsOnly) {
            continue;
        }
        $sites = [];
        // 每条语句独立计数。沿表达式传递外层调用，跨入新语句时重置，避免把闭包体算在注册点上。
        $visit = static function (Node $node, Node $owner, bool $insideCall = false) use (&$visit, &$sites): void {
            $kind = $node->getType();
            // match 各臂和独立语句各自承担说明，嵌套表达式共享所属语句的就地注释。
            if (
                // 每条独立语句重新定位说明，避免沿用外层回调注册处的注释。
                $node instanceof Stmt
                // match 的每个结果臂也需要独立说明，即使它本身不是语句。
                || $node instanceof Node\MatchArm
            ) {
                $owner = $node;
                $insideCall = false;
            }
            // 构造器、动态函数及普通方法都可能包裹下一次调用，链式接收者也属于内层调用。
            $call = $node instanceof Expr\CallLike;
            // 记录触发规则的类别，相同语句内多次命中只要求一组解释。
            if (
                // 显式分支与短路运算会改变求值路径，直接列入复核。
                in_array($kind, ['Stmt_If', 'Stmt_ElseIf', 'Stmt_Else', 'Stmt_Case', 'MatchArm', 'Stmt_Catch',
                'Expr_Ternary', 'Expr_BinaryOp_Coalesce', 'Expr_AssignOp_Coalesce', 'Expr_BinaryOp_BooleanAnd',
                'Expr_BinaryOp_BooleanOr', 'Expr_BinaryOp_LogicalAnd', 'Expr_BinaryOp_LogicalOr', 'Expr_BinaryOp_LogicalXor'], true)
                // 只有调用节点才可能构成内层调用。
                || ($call
                    // 要求外面还有一层调用，避免单次调用也被当作组装。
                    && $insideCall)
                // 先确认节点支持数组访问，才能检查索引两侧。
                || ($node instanceof Expr\ArrayDimFetch
                    // 连续下标需要解释外层与内层键的分组关系。
                    && ($node->var instanceof Expr\ArrayDimFetch
                        // 用另一数组的值作下标时也要说明映射依据。
                        || $node->dim instanceof Expr\ArrayDimFetch))
            ) {
                // 按行与所属语句分类合并原因，避免嵌套调用层数放大同一处缺口。
                $sites[$owner->getStartLine()][$owner->getType()][$kind] = true;
            }
            foreach ($node->getSubNodeNames() as $field) {
                $children = $node->{$field};
                // 参数列表与单个节点统一遍历，只在当前调用的后代中保留嵌套标记。
                foreach (is_array($children) ? $children : [$children] as $child) {
                    // 标量属性没有子表达式，递归会破坏节点类型约束。
                    if ($child instanceof Node) {
                        // 进入调用后沿参数与接收者传播标记，兄弟节点各自继承父级状态。
                        $visit($child, $owner, $insideCall
                            // 当前节点是调用时，其参数和接收者也要进入嵌套检查。
                            || $call);
                    }
                }
            }
        };
        // 空文件没有可复核语句，语法错误仍由解析器直接报告。
        foreach ($parser->parse($source) ?? [] as $statement) {
            $visit($statement, $statement);
        }
        foreach ($sites as $line => $owners) {
            foreach ($owners as $owner => $reasons) {
                ++$total;
                $index = $line - 2;
                // 类型提示可能必须贴着赋值语句，允许意图说明紧贴在单行 @var 上方。
                if (
                    // 文件开头没有前一行，先排除无效下标。
                    $index >= 0
                    // 单行类型提示可能占据紧邻位置，允许继续向上寻找意图说明。
                    && preg_match('~^\h*/\*\*?\h*@var\h+[^\r\n]+\*/\s*$~', $lines[$index])
                ) {
                    --$index;
                }
                // 文件首行没有上文，不能用负下标查找文件末尾注释。
                $before = $lines[$index] ?? '';
                // 分支接在上一块的右括号后时，允许在新块首行解释，不能借用上一块末尾的说明。
                if (in_array($owner, ['Stmt_Else', 'Stmt_ElseIf', 'Stmt_Catch'], true)) {
                    // 同行右括号之前仍属于前一个分支；独立标签则也允许上方说明。
                    $before = str_starts_with(ltrim($lines[$line - 1]), '}') ? '' : $before;
                    // 允许块首说明，空块或文件末尾没有下一行时不额外计入文本。
                    $before .= $lines[$line] ?? '';
                }
                // 只认中文就地说明，避免把 PHPDoc、被注释掉的代码或空行当成解释。
                if (! preg_match('~^\h*(?://|/\*[^*]).*\p{Han}~mu', $before)) {
                    ++$missing;
                    // 输出仓库相对路径和触发规则，便于直接定位且不泄漏本机目录。
                    printf("%s:%d %s\n", substr($file->getPathname(), strlen(dirname(__DIR__)) + 1), $line, implode(',', array_keys($reasons)));
                }
            }
        }
    }
}
printf("files: %d, groups: %d, conditions: %d, continuations: %d, missing: %d\n", $files, $groups, $conditions, $continuations, $unexplained);
// 独立门禁未遍历语句，省略没有实际分母的统计。
if (! $conditionsOnly) {
    printf("sites: %d, missing: %d\n", $total, $missing);
}
// 输出全部位置后再失败，便于一次检查多个文件。
exit($missing + $unexplained === 0 ? 0 : 1);
