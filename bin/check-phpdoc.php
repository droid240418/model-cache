<?php

declare(strict_types=1);

use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

// 统计声明而不是注释块，避免版权头、属性说明或匿名类外层方法遮住缺口。
$parser = (new ParserFactory())->createForNewestSupportedVersion();
$finder = new NodeFinder();
$counts = ['types' => 0, 'methods' => 0, 'parameters' => 0, 'prompts' => 0, 'throws' => 0];
$failures = 0;
foreach (['src', 'tests', 'bin', 'publish'] as $directory) {
    $root = dirname(__DIR__) . '/' . $directory;
    // 递归覆盖子命名空间与测试夹具，跳过目录自身和父级入口以免重复统计。
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        // 发布目录还含有非 PHP 资源，交给 PHP 解析器会把它们误当成内联文本。
        if (
            // 递归遍历包含目录，先排除无法作为源码读取的条目。
            ! $file->isFile()
            // 其他语言的注释不遵循 PHPDoc 标签约定。
            || $file->getExtension() !== 'php'
        ) {
            continue;
        }
        // 每个文件只读一次，令牌和声明检查使用同一份文本以保持行号一致。
        $source = file_get_contents($file->getPathname());
        // 局部 @var 和属性不在下方的方法统计中，按注释令牌独立检查，避免漏掉这些引用。
        foreach (PhpToken::tokenize($source) as $token) {
            // 仅检查类型标签，允许 @prompt 和示例正文讨论路径写法。
            if ($token->id !== T_DOC_COMMENT) {
                continue;
            }
            foreach (explode("\n", $token->text) as $offset => $line) {
                // 拒绝 @return list<\Vendor\Item> 与 @throws Sub\Error，允许 @return list<Item>。
                if (preg_match('~^\h*(?:/\*\*|\*)\h*@(?:phpstan-|psalm-)?(?:param(?:-out)?|return|throws|var|property(?:-read|-write)?|method|template|extends|implements|use|mixin|type|import-type)\h+.*\\\\[a-zA-Z_]~', $line)) {
                    ++$failures;
                    // 将注释内部的相对偏移加到起始行，直接定位到违规的类型标签。
                    fprintf(STDERR, "%s:%d use a short PHPDoc type name\n", $file->getPathname(), $token->line + $offset);
                }
            }
        }
        $nodes = $parser->parse($source);
        foreach ($finder->findInstanceOf($nodes, ClassLike::class) as $type) {
            foreach ([$type, ...$type->getMethods()] as $node) {
                $doc = (string) $node->getDocComment();
                $issues = [];
                // 首行必须有摘要。仅有 @template 或 @property 的声明不算有职责说明。
                if (! preg_match('~^/\*\*\s*(?:\*\s*)?[\p{L}\p{N}]~u', $doc)) {
                    $issues[] = 'summary';
                }
                // 每个声明只保留一条有内容的提示，避免空标签或两份互相矛盾的维护要求。
                if (
                    // 每个声明只能有一个维护提示，重复标签会产生歧义。
                    preg_match_all('/^\h*\*\h+@prompt\b/m', $doc) === 1
                    // 标签存在还要有正文，空提示无法传递维护约束。
                    && preg_match('/^\h*\*\h+@prompt\h+\S.+/mu', $doc)
                ) {
                    ++$counts['prompts'];
                } else {
                    // 与摘要等问题一起报告，便于一次修完同一声明的所有缺口。
                    $issues[] = '@prompt';
                }
                // 类型与方法分开统计，不能用类上的泛型标签抵扣成员的参数契约。
                if ($node instanceof ClassLike) {
                    ++$counts['types'];
                } else {
                    // 以签名为分母，漏写整组参数时也要计入覆盖缺口。
                    ++$counts['methods'];
                    $counts['parameters'] += count($node->params);
                    // 泛型和回调类型可带空格。逐一对照形参，拒绝缺名、乱序、重复或没有说明的条目。
                    // 只统计独立标签，例如 @param int $id；@param-out int $id 另行描述引用传出值。
                    preg_match_all('/^\h*\*\h+@param(?=\h|$)\h*(.*)$/m', $doc, $tags);
                    // 遍历形参无法发现多出的旧标签，先比总数再按位置核对名称。
                    if (count($tags[1]) !== count($node->params)) {
                        $issues[] = '@param count';
                    }
                    foreach ($node->params as $index => $parameter) {
                        $name = $parameter->var->name;
                        // 例如 int $id 主键有效，int $ids 或仅写 $id 都不能说明当前形参。
                        if (! preg_match('/^\S.*\h+\$' . preg_quote($name, '/') . '\h+\S/u', $tags[1][$index] ?? '')) {
                            $issues[] = '@param $' . $name;
                        }
                    }
                    // void 无需解释返回值；其他类型须说明含义，且多条声明会产生歧义。
                    if (
                        // 缺失或重复的返回标签都无法唯一确定契约。
                        preg_match_all('/^\h*\*\h+@return\b/m', $doc) !== 1
                        // 只有 void 可以省略结果说明，其他返回值需要交代含义。
                        || ! preg_match('/^\h*\*\h+@return\h+(?:void\h*$|\S.*\h+\S)/m', $doc)
                    ) {
                        $issues[] = '@return';
                    } elseif (
                        // 有原生返回类型时才能直接比对 void 语义。
                        $node->returnType !== null
                        // 构造器不能声明原生返回类型，仍需单独核对文档中的 void。
                        || $node->name->toLowerString() === '__construct'
                    ) {
                        // 构造器没有原生返回声明但固定写 void；普通无声明方法仍可能返回值。
                        $void = $node->returnType === null
                            // 只有简单类型标识符能直接表示 void，联合类型不能按名称比较。
                            || ($node->returnType instanceof PhpParser\Node\Identifier
                            // 忽略原生类型声明中的大小写差异。
                            && $node->returnType->toLowerString() === 'void');
                        // 真正有返回值的方法若标为 void，会误导调用方丢弃结果。
                        if ($void !== (bool) preg_match('/^\h*\*\h+@return\h+void\b/m', $doc)) {
                            $issues[] = '@return void mismatch';
                        }
                    }
                    // 能检查标签形状，不能仅凭语法树判定跨容器和回调传播的异常全集。
                    $counts['throws'] += preg_match_all('/^\h*\*\h+@throws\b/m', $doc);
                    // @throws Error 缺少触发原因；@throws Error 回调失败 才能供调用方判断。
                    if (preg_match('/^\h*\*\h+@throws\b(?!\h+\S+\h+\S)/m', $doc)) {
                        $issues[] = '@throws description';
                    }
                }
                // 同一声明只算一次失败，继续扫描以便 CI 列出所有位置。
                if ($issues) {
                    ++$failures;
                    // 把同一声明的缺口合成一行，便于按文件和声明起始位置修订。
                    fprintf(STDERR, "%s:%d %s\n", $file->getPathname(), $node->getStartLine(), implode(', ', $issues));
                }
            }
        }
    }
}
foreach ($counts as $label => $count) {
    echo $label, ': ', $count, PHP_EOL;
}
// 汇总完毕再按是否存在缺口决定 CI 退出码，保留失败时的覆盖统计。
exit($failures === 0 ? 0 : 1);
