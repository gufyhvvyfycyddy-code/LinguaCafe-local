# Text Reader Smoke Guard

## 目的

保护阅读页 / 查词栏核心行为，防止后续 `TextBlockGroup.vue` / `VocabularySideBox.vue` / `WordSensesList.vue` 等组件重构引入回归（regression）。

## 运行前提

- 本地项目 `php artisan serve` 已在运行（推荐通过 `--base-url` 参数指定地址，默认 `http://localhost:8000`）
- 浏览器已登录（通过 `/login` 页面）
- 开发环境需要有一个可登录的本地测试用户（登录方式由用户在本地环境自行准备，不写入仓库）
- 已存在一个当前登录用户**真实拥有**的英文章节（默认 chapter 5，可通过 `--chapter-id` 覆盖；详见下方"可配置 smoke chapter"）
- 该章节已保存 AI 阅读辅助数据（含 `substantive` 在 sentence_index=0 的 AI 建议）
- 本机已有 Python + Playwright（如果本机已有 Playwright，可运行自动脚本。如果没有，不要在本轮任务中安装依赖，改用手动 smoke）

## 不变量

本轮 smoke 不应违反以下不变量，违反即报告：

1. **不创建 WordSense**
2. **不创建 ReviewCard**
3. **不创建 ReviewLog**
4. **不点击"保存新释义"按钮**
5. **不调用外部 AI API**
6. **不清库**

## P0 用例（必须通过）

| # | 用例 | 检测方式 |
|---|------|----------|
| 1 | 点击 `substantive` 后右侧查词栏出现 | DOM 查询 `#vocab-side-box` 可见 |
| 2 | Vuex 写入 `word`, `lemma`/`studyBase`, `chapterId`, `sentenceIndex` | `page.evaluate()` 读取 Vuex state |
| 3 | 本次点击的 AI lookup 路径、`word=substantive`、`lemma=substantive`、`sentence_index=0` 正确且 HTTP 200 | Playwright Network 请求与响应监听 |
| 4 | 成功的词汇 AI 建议行可见：同一行包含精确 `AI` 标签、`实质性的` 释义及 `使用此释义` 按钮；加载、错误、词组或其他区域的文字不能替代 | Sidebar 内同一可见 DOM 行检查 |
| 5 | 点击 AI "使用此释义"后 AddSenseForm 打开并预填 | DOM 查询 `.sense-form` 可见 |
| 6 | 点击词典加号后 AddSenseForm 打开并预填 | DOM 查询 `.sense-form` 可见 |
| 7 | 全部交互结束后仍未出现 `POST /senses/manual` 请求 | 全程 Network 监听，最后读取结果 |

## P1 用例（建议通过）

| # | 用例 | 检测方式 |
|---|------|----------|
| 8 | 900px viewport 下右侧栏消失（fallback 到 popup） | 设置 viewport 900px，`#vocab-side-box` 不可见 |
| 9 | 词典结果保持三列布局（grid 样式）+ 加号存在 | DOM 检查 `.dictionary-definition-row` 的 `display: grid` |
| 10 | 工具栏不遮挡右侧查词栏 | 检查 `#toolbar-box` 的 `float: left` 和位置 |

## 运行方式

### 自动 smoke（推荐）

```powershell
python tools\smoke\text_reader_smoke_guard.py --base-url http://localhost:8000
```

如果已有保存的 auth session，可附带 `--auth` 参数（auth 文件不应提交到仓库）：

```powershell
python tools\smoke\text_reader_smoke_guard.py --base-url http://localhost:8000 --auth <path-to-auth.json>
```

要求：
- Python 3.8+
- Playwright 已安装（`pip list | findstr playwright`）
- `playwright install chromium` 已完成
- 本地 dev server 已在指定地址运行（默认 `http://localhost:8000`）
- 用户已登录（脚本会检查登录状态，如未登录则提示手动操作）

## 可配置 smoke chapter

`text_reader_smoke_guard.py` 默认打开 `/chapters/read/5`。如果当前登录的测试用户**没有** chapter 5 的访问权（chapter 不属于该用户、被软删除、或不是英文内容），请通过 `--chapter-id` 指定一个该用户**真实拥有**的英文章节：

```powershell
# 默认行为（等价于 --chapter-id 5）
python tools\smoke\text_reader_smoke_guard.py --base-url http://localhost:8000

# 当前用户拥有 chapter 12，跑 chapter 12
python tools\smoke\text_reader_smoke_guard.py --base-url http://localhost:8000 --chapter-id 12

# 同时使用保存的 auth session 与自定义 chapter
python tools\smoke\text_reader_smoke_guard.py --base-url http://localhost:8000 --chapter-id 12 --auth <path-to-auth.json>
```

`--chapter-id` 会同时驱动：
- 阅读页 URL：`{base-url}/chapters/read/{chapter-id}`
- P0.2 Vuex 断言：`chapterId` 必须等于 `--chapter-id`
- P0.3 AI lookup URL 断言：必须匹配 `/chapters/ai-assist/lookup/{chapter-id}` 及相应查询参数，并收到 HTTP 200

隔离验收可指定 `--screenshot-dir <run-owned-directory> --local-only`；前者避免写入共享截图目录，后者仅允许指定 loopback base URL 的同源浏览器网络请求。

### Lab-4 教训：禁止为了 smoke 修改数据库归属

> 本节由 `TRAE-Smoke-Guard-ChapterId-1` 写入，起因是 Lab-4 期间本地 Agent 为了让 `/chapters/read/5` 验证通过，错误地修改了数据库 book/chapter/user_id 归属，造成数据污染，被拒绝合入。

为了跑 smoke 而做以下任何操作，都是**严重违规**，必须立即停止并报告：

1. **禁止**修改 `books.user_id` / `chapters.user_id` 来让测试用户"获得" chapter 5 的访问权。
2. **禁止**为测试用户复制 / 克隆 `EncounteredWords` 记录来伪造阅读痕迹。
3. **禁止**把测试用户 `is_admin` 设为 1 来绕过章节归属校验。
4. **禁止**修改 `unique_word_ids`、`chapter_ai_reading_assists` 等 smoke 依赖的数据。
5. **禁止**执行 `migrate:fresh` / `db:wipe` / `drop` / `truncate` 来"重置" smoke 数据。
6. **禁止**执行 rollback 来回退 smoke 期间产生的副作用（rollback 只能由专门授权的数据修复任务执行，如 `Pre-Codex-Executor-Readiness-1`）。

**正确做法**：选择一个测试用户真实拥有的英文章节，用 `--chapter-id` 指定它。如果该用户没有任何含 `substantive` + AI 建议的章节，那就报告"smoke guard 当前环境不可跑"，等待网页端 GPT 决定是补充环境还是跳过 smoke，**而不是动数据库**。

smoke guard 的全部意义就是只读验证。任何为了让 smoke 通过而修改数据库的行为，都破坏了 smoke 作为回归保护网的价值。

### 手动 smoke（备选）

如果 Python / Playwright 不可用，按以下步骤手动执行：

1. 打开登录页面，用本地测试用户登录
2. 导航到 `/chapters/read/5`
3. 点击 `substantive` 单词
4. 确认右侧查词栏出现
5. 确认 AI 建议区域的同一成功词汇行显示 `AI`、`adj`、`实质性的`、`使用此释义`，而非加载或错误提示
6. 点击"使用此释义"，确认添加释义表单打开，词性和中文释义已预填
7. 关闭表单
8. 展开词典结果，点击一个词典加号，确认表单预填
9. 关闭表单
10. 设置浏览器宽度为 900px，确认查词栏不再显示
11. 恢复宽度，再次点击 `substantive`，确认查词栏恢复
12. 打开浏览器 DevTools → Network，确认没有 `POST /senses/manual`
13. 截取含查词栏的完整截图，保存到 `D:\Document\lingl\text-reader-smoke-guard-screenshots\manual\`

## 失败处理

如果 smoke 失败：

1. **不要顺手修业务代码**。停止操作，记录失败上下文。
2. 记录失败值、期望值、截图、Network 请求、DOM 文本。
3. 判断是：
   - **保护网缺陷**：smoke 脚本断言不准确 → 修复 smoke 脚本
   - **回归**：业务代码行为变更 → 必须归因到哪次 commit
   - **环境不满足**：章节数据或用户数据不正确 → 补充环境
   - **contract-mismatch**：smoke 期望与当前产品契约不一致 → 记录为 contract-mismatch，不改业务代码
4. 把所有信息贴回给网页端 GPT 做判断。

## MCP / webapp-testing 视觉验收（优先）

### 适用场景

阅读页相关改动优先执行 MCP / webapp-testing 视觉验收。Python smoke guard 仍保留，用于快速自动断言。

### 验收步骤

MCP 视觉验收步骤至少包括：

1. 打开 `/chapters/read/5`
2. 点击 `substantive` 单词
3. 截图阅读页打开状态（含页面整体布局）
4. 截图右侧查词栏（确认宽度、位置、内容正常）
5. 检查 AI 建议区域（确认 AI 建议、词性、释义文本、使用此释义按钮可见）
6. 点击"使用此释义"
7. 截图 AddSenseForm 预填状态（确认词性、中文释义已预填）
8. 展开词典结果，点击词典加号
9. 截图词典加号预填状态
10. 设置 viewport 宽度 900px，截图窄屏 fallback 状态
11. 在 Network 面板确认没有 `POST /senses/manual` 请求

### 截图目录

建议保存到以下目录（不提交到 git）：

```
D:\Document\lingl\mcp-browser-smoke-screenshots
```

### 安全说明

- auth 文件只允许本地使用，不提交到 git
- 不在报告中粘贴 auth 文件内容
- 不写入账号密码
- 截图只用于当前任务验证，不扩散

## 后续使用规则

1. **每次修改以下文件前后，都必须先跑 smoke guard：**
   - `TextBlockGroup.vue`
   - `VocabularySideBox.vue`
   - `WordSensesList.vue`
   - `VocabularySearchBox.vue`
   - `AddSenseForm.vue`
   - `AiSuggestionPanel.vue`
   - `VocabularyBox.js`
2. **每次修改布局相关 file**（`TextReader.vue`、`TextReader.scss`、`VocabularySideBox.scss`），至少跑 P1 用例。
3. **任何 smoke 失败都必须归因**，不归因不可进入下一任务。
4. 如果 smoke 持续通过，可逐步放宽部分断言为 warning。
