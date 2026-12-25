// Run with node web/tests/markdown-hints.js. Both Markdown backends use this parser.
const assert = require('assert').strict;
const marked = require('../public/js/uoj-marked');

const hints = marked([
  '题目正文',
  '',
  '> [!HINT] 第一步',
  '> 先看 **维度** 与 `mask`。',
  '>',
  '> - 行数 $n$',
  '> - 列数 $m$',
  '',
  '> [!HINT]',
  '> ~~~python',
  '> x = 2',
  '> ~~~',
  '## 输入格式'
].join('\r\n'));

assert.equal((hints.match(/<details class="uoj-hint">/g) || []).length, 2);
assert.equal((hints.match(/<\/details>/g) || []).length, 2);
assert.ok(hints.startsWith('<p>题目正文</p>'));
assert.ok(hints.includes('展示提示') && hints.includes('收起提示'));
assert.ok(hints.includes('第一步</summary>'));
assert.ok(hints.includes('<strong>维度</strong>') && hints.includes('<code>mask</code>'));
assert.ok(hints.includes('<li>行数 $n$</li>'));
assert.ok(hints.includes('<pre><code class="sh_python">x = 2</code></pre>'));
assert.ok(hints.endsWith('</details>\n<h2>输入格式</h2>\n'));
assert.ok(marked('> [!hint] x < y & z\n> test').includes('x &lt; y &amp; z</summary>'));
assert.equal(marked('> 引用'), '<blockquote>\n<p>引用</p>\n</blockquote>\n');
for (const literal of [
  '> [!HINT]',
  '> [!HINT] 没有提示正文\n普通段落',
  '~~~\n> [!HINT]\n> 代码示例\n~~~',
  '    > [!HINT]\n    > 缩进代码',
  '正文中的 [!HINT] 标记'
]) {
  assert.ok(!marked(literal).includes('<details'), literal);
}
