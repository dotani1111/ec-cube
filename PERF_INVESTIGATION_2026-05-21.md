# EC-CUBE 4.4 性能調査メモ (2026-05-21〜)
*プロジェクト名: **ec-tune***

## 1. 経緯

別セッションの Claude から提案された PoC「`Kernel::loadEntityProxies()` の Finder I/O を静的リスト化して撲滅」について、 効果と妥当性を検証するため**実測を行った**。

結論として元プランは現状では merge する価値が無いと判断。 副産物として、 TOP ページの実際のホットスポットを特定。

## 2. 環境

| 項目 | 値 |
|---|---|
| ベース | `4.4` ブランチ (origin/4.4 と同期、 base sha `e12b6e6b3e`) |
| 計測 worktree | `/Users/daichi_otani/dev/ec-cube/eccube4/.wt-perf-measure` |
| 計測ブランチ | `dev/perf-measure-4.4` |
| PHP | 8.3.31 |
| OPcache | enable=On / enable_cli=Off (web 計測は CLI override で On に) |
| APP_ENV | prod (debug=0) |
| サーバ | PHP 内蔵サーバ `php -S 127.0.0.1:8123 -t .` |
| DB | SQLite (`var/eccube.db`) |
| 計測対象 URL | `http://127.0.0.1:8123/` (TOP ページ) |
| 計測方法 | warmup 10 → ログ truncate → 計測 30 リクエスト |
| プラグイン数 (テスト用) | 8 個 (`AnnotatedRouting`, `EntityExtension`, `EntityForm`, `FormExtension`, `HogePlugin`, `MigrationSample`, `PurchaseProcessors`, `QueryCustomize`) |

## 3. 計測コード

worktree `dev/perf-measure-4.4` に以下を仕込んだ。 全て**計測専用、 本体 merge 対象外**:

- `src/Eccube/Kernel.php` に `perfLog()` static + hrtime 計測コード
  - `Kernel::__construct` / `parent::__construct` / `loadEntityProxies` / `boot` / `parent::boot` / `registerBundles` の各区間
  - `loadEntityProxies` 内は Finder 走査時間と require_once 時間を分離
  - **副作用**: `registerBundles()` を yield generator → return array に変更 (perfLog を末尾で取るため)
- `src/Eccube/EventListener/PerfMeasureListener.php` (新規)
  - kernel.request / kernel.controller / kernel.response / kernel.terminate の各 transition を計測
  - main / sub request を分離
  - controller 名を捕捉
- `var/perf_measure.sh` (新規)
  - proxy ファイル N 個生成 → サーバ起動 → warmup → 30 計測 → 集計 を 1 コマンドで

## 4. 計測結果

### 4.1 元プラン (loadEntityProxies 静的化) の検証

proxy ファイル数 N を変えて `Kernel::loadEntityProxies` の所要時間を測定。

| N | total response | loadEntityProxies | Finder | require_once | レスポンス比 |
|---|---|---|---|---|---|
| 0 | 18.6 ms | 0.19 ms | 0.10 ms | 0.00 ms | 1.0% |
| 10 | 17.7 ms | 0.22 ms | 0.13 ms | 0.01 ms | 1.3% |
| 50 | 18.9 ms | 0.62 ms | 0.30 ms | 0.23 ms | 3.3% |
| 100 | 18.8 ms | 1.04 ms | 0.51 ms | 0.44 ms | 5.6% |
| 200 | 19.7 ms | 1.14 ms | 0.92 ms | 0.12 ms | 5.8% |

**判定**:

- 線形劣化は事実だが、 傾きは ~0.005ms/file (Finder のみ)。 require_once は OPcache がかなり効くため warm 状態ではほぼ消える
- 実運用での proxy 数は 10〜20 件オーダー。 全レスポンスの 1〜2% に留まる
- N=200 の極端ケースでも全体の 6% 程度
- 静的リスト化で削れるのは Finder 部分のみ = **理論最大改善 ~1ms (体感不可能)**
- **元プランは現実的シナリオで merge する価値が無い**

### 4.2 TOP ページのリクエストライフサイクル内訳

OPcache warm 状態、 prod 環境、 30 リクエスト平均、 proxy 0 件状態:

| 区間 | n | avg (ms) | 全体比 |
|---|---|---|---|
| **TOTAL response time (curl)** | 30 | **19.0** | 100% |
| **TOTAL master (request→terminate)** | 30 | **16.2** | 85% |
| ├ Kernel boot (`__construct` + `boot`) | 30 | 0.55 | 3% |
| ├ master: request→controller (routing+early listeners) | 30 | 3.32 | 17% |
| ├ master: controller→response 全体 (含む sub) | 30 | 12.61 | 66% |
| │  ├ master TopController + main render (推定) | — | ~5.3 | 28% |
| │  └ sub-requests 4 個合計 | — | ~7.3 | 38% |
| └ master: response→terminate | 30 | 0.14 | 1% |
| (差分: HTTP + network overhead) | — | ~2.8 | 15% |

### 4.3 サブリクエスト内訳

`{{ render(controller(...)) }}` で呼ばれるブロック群:

| ブロック | コントローラ | 1 リクエスト中の呼出回数 | avg (ms) | 累計 |
|---|---|---|---|---|
| 🔥 新着商品 | `Block\AutoNewItemController::index` | 1 | 3.83 | 3.83 |
| 🚨 商品検索 | `Block\SearchProductController::index` | **2** | 1.06 | 2.12 |
| カレンダー | `Block\CalendarController::index` | 1 | 1.33 | 1.33 |
| **合計** | | 4 (sub-request count) | | **~7.3** |

## 5. 主な発見

### 5.1 元プランの仮説判定

| 仮説 | 結果 |
|---|---|
| 「proxy が増えると線形に劣化する」 | ✅ 確認された (Finder ~0.005ms/file) |
| 「`loadEntityProxies` が最上位原因」 | ❌ **完全否定** (N=200 でも 6%、 現実的 N で 1〜2%) |

### 5.2 実際のホットスポット

```
🔥🔥🔥  サブリクエスト 4 個                ~7.3 ms  (38%)
🔥🔥    master TopController + main render  ~5.3 ms  (28%)
🔥      master 早期 listeners               ~3.3 ms  (17%)
```

### 5.3 SearchProductController が 2 回呼ばれている

商品検索フォームが 1 リクエスト中で **2 回サブリクエスト発行**されている。 静的なフォームのはずなので、 これは恐らく:

- 設定上 2 箇所のレイアウト枠に配置されている
- PC / SP レイアウトの両方で実行されている
- どこかでブロック設定がダブっている

**修正できれば ~1ms (全体の 5%) 削減可能、 工数は調査込みで 1 時間程度**。

### 5.4 AutoNewItemController が単独 3.83ms = 最重ブロック

新着 5 商品をリストするブロック。 コードを読む限り **N+1 クエリ**の典型パターンが疑われる:

- `getQueryBuilderBySearchData` は Product のみを SELECT
- Twig 描画中に `Product.main_list_image` / `Product.hasProductClass` / `Product.getPrice02IncTaxMin/Max` 等の lazy collection アクセスが発生
- 5 商品 × (ProductImage + ProductClasses lazy load) で 10〜12 クエリ発行の可能性

### 5.5 AutoNewItem の N+1 完全確定 (DBAL Middleware 計測結果)

`Eccube\Doctrine\Middleware\PerfQueryMiddleware` (計測専用) を仕込んで SQL を実測。 1 リクエスト中に AutoNewItem だけで **22 クエリ発行**を確認。

**1 リクエスト内訳 (合計 22 件)**:

| クエリ種別 | 件数 | 説明 |
|---|---|---|
| Product (初期取得 5商品) | 1 | 0.575 ms (重い) |
| ProductImage | 5 | 各商品 lazy load |
| ProductClass | 5 | 各商品 lazy load |
| ProductStock | 5 | 各 ProductClass の lazy load |
| TaxRule (per-class) | 5 | 各 ProductClass の lazy load |
| TaxRule (master) | 1 | 初回のみ |
| **合計** | **22** | |

**所要時間内訳**:

| カテゴリ | 推定時間 |
|---|---|
| SQL 実行 (純粋) | 約 0.7 ms |
| Doctrine hydration (22 回エンティティ化) | 約 1.0 ms |
| Twig render (5 商品 × 複数 accessor) | 約 1.5 ms |
| その他 HttpKernel パイプライン等 | 約 0.6 ms |
| **AutoNewItem 合計** | **3.83 ms** |

**修正方針 (採用判断は別)**:

```php
$qb = $this->productRepository->getQueryBuilderBySearchData([...])
    ->addSelect('pi', 'pc', 'ps')
    ->leftJoin('p.ProductImage', 'pi')
    ->leftJoin('p.ProductClasses', 'pc')
    ->leftJoin('pc.ProductStock', 'ps')
    ->setMaxResults(5);
```

⚠ **罠**: Doctrine の fetch join + setMaxResults は to-many 関連 で行数が膨らみ `setMaxResults` の意味が壊れる。 `Paginator` を使うか、 「先に id 5 個取る → 次にその id で fetch join」の 2 段構造が必要。

推定改善幅: 22 → 2〜3 クエリで、 約 **0.5〜1ms 削減** (全体の 3〜5%)。 TOP ページとしては誤差レベルだが、 **同じパターンが他ページに居る可能性は高い**ので調査価値あり。

## 5.6 横展開調査: N+1 は AutoNewItem だけだった

商品一覧 / 検索結果 / 商品詳細を同じ middleware 計測で確認。 結果、 **N+1 パターンは AutoNewItem 1 箇所のみに局所化**されていることが判明。

### 計測結果サマリ (warm, 30 req avg, 商品 20 件構成)

| ページ | warm 応答 | SQL 数 (warm) | result cache | N+1 状態 |
|---|---|---|---|---|
| TOP / | 19 ms | 22 (AutoNewItem 内) | 無し | **🔥 N+1 確定** |
| /products/list | 33 ms | 2 | ✅ `enableResultCache(10s)` | 無し |
| /products/list?name=test | 35 ms | 2 | ✅ | 無し |
| /products/detail/2 | 16 ms | 2 | ✅ MapEntity expr | 無し |
| /products/list (B: cache miss) | **60 ms** | 12 | (TTL 経過) | 無し |

### B シナリオ (cache miss but everything else warm) の意義

`eccube_result_cache_lifetime_short: 10` (秒) という短 TTL のため:

- 高負荷時 (>1 req/10s): warm 33ms が支配的
- 低負荷時 (req < 1 / 10s): 毎リク B = 60ms
- フル cold (admin cache:clear): 400ms (稀)

**production の "デフォルト" は B シナリオの可能性が高い**。 我々の最初の 30 連発計測は ~5 秒で実行したため C シナリオしか見ていなかった。

### Block コントローラ別の DB アクセスパターン

| Block | 使用 Repository | enableResultCache | 評価 |
|---|---|---|---|
| **AutoNewItemController** | ProductRepository / ProductListOrderBy | **無し** | **🔥 N+1 唯一の真犯人** |
| CalendarController | CalendarRepository | 無し | 1 クエリのみ |
| CartController | 無し (CartService セッション) | — | DB アクセス無し |
| SearchProductController | 無し (静的フォーム) | — | DB アクセス無し |

EC-CUBE 4.4 の他の主要ページは既に対策済み:

- `enableResultCache(10s)` で SQL 結果キャッシュ (ProductController::index)
- `findProductsWithSortedClassCategories` で fetch join を明示
- `MapEntity(expr: 'repository.findWithSortedClassCategories(id)')` で商品詳細もまとめ取得

**AutoNewItem だけ取り残されている**理由 (推測):

- 「ブロックなので軽い (5件)」と判断され改善対象外
- TOP ページが重い実害が出るほどでなかった (現に 19ms 健全)

修正は前述の fetch join + Paginator 方式、 もしくは AutoNewItem にも `enableResultCache` を入れる、 のどちらかでよい。 後者の方が圧倒的に簡単で副作用も少ない:

```php
$query = $qb->getQuery()
    ->enableResultCache($this->eccubeConfig['eccube_result_cache_lifetime_short']);

return ['Products' => $query->getResult()];
```

**これで warm 時は 22 → 2 クエリ、 cold (B) も hydration cache 効果で改善**。

## 5.7 別パターン発見: ProductController::index の AddCartForm loop

商品一覧 33ms の内部分解で見えた **別タイプのスケール問題**。

### /products/list の内部分解 (warm, 30 req avg)

| 段階 | avg (ms) | controller 比 |
|---|---|---|
| PCtrl[1] searchForm 構築 + handleRequest | 2.10 | 8% |
| PCtrl[2] getQueryBuilderBySearchData + event | 0.12 | 0% |
| PCtrl[3] paginator->paginate (SQL+hydration) | 3.16 | 12% |
| PCtrl[4] findProductsWithSortedClassCategories | 3.01 | 11% |
| **PCtrl[5] AddCartForm × 20** | **5.88** | **22%** ⚠ |
| PCtrl[6] createView + return prep | 0.15 | 1% |
| PCtrl 内部処理 計 | 14.42 | 54% |
| **残り = Twig render + view 層** | **~12.0** | **46%** |
| ProductController::index 全体 | 26.47 | 100% |

### AddCartForm loop の問題

```php
foreach ($pagination as $Product) {
    $builder = $this->formFactory->createNamedBuilder('', AddCartType::class, null, [...]);
    $forms[$Product->getId()] = $builder->getForm()->createView();
}
```

各商品に「カートに追加」ボタン用の **Symfony Form を 1 つずつ生成 + createView**。 CSRF トークン込み。

- 20 商品 → 5.88ms
- 40 商品 → 約 11.8ms (線形)
- **「カートに追加」を JS で id を POST するだけの実装に変えれば数十倍速くなる**

ただし CSRF + 既存 JS との互換性を考えると改修は中程度の工数。 ROI は高い (商品一覧のページサイズが増えるほど効果大)。

## 5.8 結論: TOP ページの "本当の" 問題

これまでの調査を統合すると、 EC-CUBE 4.4 の TOP / 一覧 / 詳細ページの実態:

| 観点 | 結論 |
|---|---|
| 元プラン (loadEntityProxies 静的化) | ❌ 影響範囲が極小、 投資価値なし |
| TOP ページの性能 | ✅ 19ms 健全。 ただし AutoNewItem だけ 22 クエリ N+1 が潜む |
| 商品一覧 / 検索 / 詳細 | ✅ 既に最適化済 (result cache + fetch join) |
| **唯一の "見つけたら直したい" バグ** | **AutoNewItem に `enableResultCache` が無い** (1 行追加で済む) |
| 一覧の隠れた別問題 | **AddCartForm × 商品数** がページサイズに線形スケール |
| production の典型応答時間 | warm ~33ms / cache miss ~60ms / full cold ~400ms |

## 6. 重要な現実認識 (改善判断の前提)

> TOP ページの **19ms は EC-CUBE として極めて健全**な数字。

つまり以下の改善候補の動機は「ユーザ体感の改善」ではない:

- 同時アクセス耐性 (CPU 削減 → スループット向上)
- DB 負荷削減
- 将来の機能追加で重くなったときのバッファ

**「サイトが遅い」「ユーザが待たされている」が主訴なら、 TOP ではなく目に見えて遅いページ (商品検索結果、 マイページ等) を別途プロファイルすべき**。

## 7. 改善候補と工数

優先度順:

| 候補 | 内容 | 推定改善幅 | 工数 | 副作用リスク |
|---|---|---|---|---|
| **B0** | SearchProduct 二重実行の解消 | ~1 ms (5%) | 1h | 低 |
| **B1** | ブロック内 PHP レベルフラグメントキャッシュ | ~6 ms (30%) | 1〜2日 | 中 (無効化設計) |
| **C** | AutoNewItem の N+1 解消 (fetch join) | ~1〜1.5 ms (5〜8%) | 半日 | 低 |
| B2 | Symfony HttpCache + ESI | ~7 ms (35%) | 3日〜1週 | 中〜高 |
| B3 | Varnish / Nginx 外部 reverse proxy | ~10 ms (50%) | 2週〜 | 高 (運用負荷) |
| D | kernel.request listener 群の調査 | ~1〜2 ms | 中 | 中 |

## 5.9 プラグイン起因の overhead 計測 (追加調査、 2026-05-22 〜 25)

「物理配置」と「DB 有効化」を区別した上で、 **有効化された plugin が per-request にどれだけ overhead を追加するか**を計測。

### 5.9.1 計測手法のアップデート (重要)

1 回計測は cache 状態 + outlier の影響が大きい。 以下に変更:

- **5 回繰り返して median 比較** (1 回目を除外する判断もする)
- enabled / disabled の切替前に **必ず `eccube:generate:proxies` + `cache:clear`**
- 各 perf_measure.sh 実行内では warmup 10 リクエスト → 計測 30 リクエストを継続

### 5.9.2 検証パターン

| state | 内容 | 中央値 |
|---|---|---|
| baseline (8 fixtures disabled) | プラグイン全 disable | **125.6 ms** |
| 8 fixtures enabled | テスト用 fixture を 8 個有効化 | 125.7 ms (差: ~0 ms) |
| **自作 PerfDummy 1 個** | kernel.request / controller / response 3 listener | **126.7 ms (差: +1.0 ms)** |

### 5.9.3 8 fixtures が overhead 0 だった理由

fixture プラグインたちは **per-request に走るコードを持っていない**:

| Plugin | 何をする | TOP 描画で走る? |
|---|---|---|
| AnnotatedRouting | route 3 個追加 | ❌ |
| EntityExtension | Customer に trait | ❌ |
| EntityForm | Product に trait | △ |
| FormExtension | EntryType 拡張 | ❌ |
| HogePlugin | route 1 個追加 | ❌ |
| MigrationSample | BaseInfo に trait | △ |
| PurchaseProcessors | PurchaseFlow validator | ❌ |
| QueryCustomize | Admin 用 customizer | ❌ |

EC-CUBE のプラグイン設計が良く、 **不要な per-request コストを避けている** 証拠でもある。

### 5.9.4 PerfDummy で計測した単位コスト

`app/Plugin/PerfDummy/EventListener/PerfDummyKernelListener.php` (3 イベント、 各 listener は軽量処理: locale 取得、 attribute セット、 header 付与)。

結果: **3 kernel listener で +1 ms 程度**。

単位換算 (推定):
- 1 listener call (master request) ≈ 0.1 ms
- onController は sub-request でも走るので、 sub 数だけコストが乗る

### 5.9.5 production スケール推定

仮に **N 個の plugin が各 3 個の kernel listener を持つ** 場合:

| 想定 N | listener 数 | overhead 推定 |
|---|---|---|
| 5 | 15 | ~5 ms |
| 10 | 30 | ~10 ms |
| 20 | 60 | ~20 ms |
| 50 | 150 | ~50 ms |

EC-CUBE plugin store の人気プラグインは多くが `kernel.request` を subscribe する。 production で 10〜20 個入っていれば **真の overhead は 10〜20 ms** がベースライン。

### 5.9.6 未解決: fresh install で TOP が 19 ms → 125 ms に悪化

`eccube install` 後の状態が元 (ec-cube-claude から copy した DB) と比較して **大幅に遅い**:

| 状態 | TOP |
|---|---|
| 元 DB (ec-cube-claude copy) | 19 ms |
| fresh install (blocks 違う構成) | 125 ms |

差 +106 ms。 原因候補:

- レイアウト構成の違い (block layout)
- 商品 / カテゴリ等のデータ量の差
- entity proxy の有無 (fresh install 後は 3 proxy 生成済)
- なんらかの dev mode 設定残り (要調査)

本筋 (plugin overhead) からはズレるため、 別タスクとして切り出す。

### 5.9.7 【解決】125ms ギャップの正体 = OPcache 欠落 (2026-05-27)

調査の途中でユーザが **mise で PHP を入れ直した** ため、 新 PHP に **OPcache 拡張がロードされていなかった**。 これが 125ms の正体。

| 状態 | TOP |
|---|---|
| OPcache 無し (mise 素の状態) | 125 ms |
| OPcache 有効化後 | **13 ms** |

`perf_measure.sh` は `php -d opcache.enable=1` を渡していたが、 **拡張自体が無いので無効**だった (`php -m | grep -i opcache` が空)。

**対処**: mise の `conf.d/php.ini` に以下を追記:

```ini
zend_extension=opcache.so
opcache.enable=1
opcache.enable_cli=1
opcache.memory_consumption=128
opcache.interned_strings_buffer=8
opcache.max_accelerated_files=10000
opcache.validate_timestamps=1
opcache.revalidate_freq=2
```

**教訓**: 性能計測の前に必ず `php -m | grep -i opcache` で拡張ロードを確認する。 OPcache 無しだと全数値が 5〜10 倍水増しされる。

**含意**: 5.9.1〜5.9.6 の絶対値の一部 (125ms 系のベースライン) は OPcache 無しで測ったため水増し。 ただし enabled/disabled の**比較デルタ自体は同一環境同士なので有効**。 最初期の 19ms / 33ms / 16ms の計測は旧 homebrew PHP (OPcache 有効) で行ったため、 そちらが正しい基準。 AddCartForm の 5.88ms 等の絶対値は OPcache 有効下で再計測が必要。

## 5.10 AddCartForm 詳細分解 (OPcache 有効、 2026-05-28)

OPcache 有効化後に再計測。 fixture で 50 商品 (バリエーション 1〜3) を追加して /products/list (20 商品/ページ) を測定。

### 5.10.1 全体内訳

```
ProductController::index               43.91 ms
├─ PCtrl[1] searchForm build           2.22 ms
├─ PCtrl[2] getQueryBuilder            0.11 ms
├─ PCtrl[3] paginator (SQL+hydration)  2.47 ms
├─ PCtrl[4] findProductsWithSorted...  12.58 ms  ← 🔥 最大
├─ PCtrl[5] AddCartForm × 20            10.30 ms ← 2 番手
└─ PCtrl[6] createView + return        0.18 ms
   残り (Twig render 等)               ~16 ms
```

### 5.10.2 AddCartForm の内部分解 (PCtrl[5a/5b/5c])

```
PCtrl[5] AddCartForm loop      9.52 ms  (20 forms = 0.48 ms/form)
├─ 5a createNamedBuilder     2.75 ms  (29%)
├─ 5b getForm                4.39 ms  (46%) ← 最重
└─ 5c createView             2.36 ms  (25%)
```

`getForm()` (フォームツリー解決) が最重。 `AddCartType::buildForm` が各商品ごとに以下を構築:

| フィールド | 型 | コスト要因 |
|---|---|---|
| product_id | HiddenType | 2 constraints |
| ProductClass | HiddenType | EntityToIdTransformer (Doctrine 絡み) |
| quantity | IntegerType | 3 constraints (在庫あり時) |
| **classcategory_id1** | **ChoiceType** | **バリエーション選択肢リスト構築** |
| classcategory_id2 | ChoiceType | 2 軸商品時 |
| PRE_SUBMIT listener | — | クロージャ登録 |

ChoiceType (サイズ・色など) + EntityToIdTransformer が 1 form あたり ~0.22 ms。 商品数に線形。

### 5.10.3 改善の方向性 (採用判断は別)

| 案 | 内容 | 改善幅 | UX 影響 |
|---|---|---|---|
| **E1** | バリエーション商品は一覧で add-to-cart フォームを作らず詳細リンクのみ | 大 (ChoiceType 消える) | 元々一覧から variation 選択は不可なので実質影響小 |
| E2 | フォーム定義をクラス構造で共有 | 中 | 無し (技術的に難しい) |
| E3 | createView を Twig 側で遅延 | 小〜中 | 無し |
| E4 | vanilla JS + 簡易 HTML に置換 | 大 | CSRF / JS 改修必要、 プラグイン拡張への影響 |

**E1 が筋がいい**。 一覧サムネイルからサイズ・色は選べないので、 バリエーション商品は「詳細へ」リンクが自然。

### 5.10.4 副次発見

**`findProductsWithSortedClassCategories` (12.58 ms / 29%) が AddCartForm より大きい**。 一覧ページの真の最大ホットスポットはこっち。 別途調査の価値あり (→ 5.11)。

## 5.11 findProductsWithSortedClassCategories 内部分解 (2026-05-28)

`ProductRepository::findProductsWithSortedClassCategories` を 3 段に分解:

```
PCtrl[4] 13.11 ms 合計
├─ FP[A] queryBuilder build                      0.03 ms  ( 0.2%)
├─ FP[B] getQuery + enableResultCache            0.02 ms  ( 0.1%)
└─ FP[C] getResult (cache lookup + hydration)   12.89 ms  (98%)  ← ほぼ全部
```

実測: **SQL クエリ 0 件** (`SQL[ProductController::index]` カウント = 0)。 result cache は完全に効いている。

つまり 12.89 ms は **純粋に Doctrine の hydration コスト**。 20 商品 × バリエーション (1〜3) × 9 JOIN テーブル分の Entity を毎リク復元している (推定 100〜300 Entity)。

### 5.11.1 改善案の比較 (5 案、 EC-CUBE list.twig 仕様確認後の修正版)

**重要**: 当初 E1 (バリ商品の AddCartForm を一覧から外す) を推したが、 **誤前提**だった。 `Product/list.twig:180-191` で classcategory_id1/id2 の選択 dropdown を**一覧上で直接出している** = 一覧でバリエーション選択可能。 E1 は UX 破壊なので撤回。

| 案 | 内容 | 改善幅 | 実現性 |
|---|---|---|---|
| ~~E1~~ | (撤回) バリ商品の AddCartForm を一覧から外す | — | ❌ UX 破壊 |
| F1 (限定版) | `ProductTag` JOIN だけ削る (Twig 未使用なら) | 1〜2 ms | ○ |
| F2 | 一覧用に別メソッド新設、 詳細は維持 | 5〜10 ms | △ メンテ負荷 |
| F3 | `getArrayResult()` で配列返却、 Twig 大改修 | 10〜12 ms | ❌ BC 破壊大 |
| F4 | E1 連動の ClassCategory skip | — | E1 撤回で無効 |

ClassCategory + ClassName は AddCartForm の ChoiceType (一覧上の規格選択) で必要なので skip 不可。 大きな改善は難しいのが結論。

## 5.12 残された "未調査の最大ブロック" = Twig render

PCtrl 内訳の合計が 約 27.86 ms、 ProductController::index 全体が 43.91 ms。 差分 **~16 ms は Twig render + Symfony view layer**。 ここが**未計測のまま残る最大の領域**。

仮説:
- 商品ごとの translation 呼び出しが多い (`'common.quantity'|trans` 等が 20 × 数個)
- asset URL 生成 (`asset(Product.main_list_image|no_image_product, 'save_image')`) のコスト
- form_widget の再帰展開
- include / extends による Twig コンパイル済テンプレートの読み込み

未調査なので、 ここを開けると意外な hotspot が見つかる可能性あり。

## 5.13 Docker 環境計測とホットスポット最終特定 (2026-05-28)

ホストの mise PHP → Docker (nginx + php-fpm) に環境を移行し、 ベースラインを取り直した上で list.twig / default_frame.twig に Twig マーカーを仕込んで残った未調査領域 (§5.12 ~16ms) の正体を全て特定した。

### 5.13.1 環境差分

| 項目 | 旧 (Mac mise) | 新 (Docker on Mac Docker Desktop) |
|---|---|---|
| PHP | 8.3.31 | 8.3.31 (同一) |
| Web サーバ | `php -S 127.0.0.1:8123` (内蔵) | nginx + php-fpm (container 内 :80、 host :8080) |
| OPcache | enable=On, memory=128MB, files=10000 | enable=On, memory=256MB, files=20000 |
| OPcache CLI | enable_cli=On | **enable_cli=Off** (warmup を 10→20 で補正) |
| JIT | buffer=0 (無効) | buffer=0 (無効) ← 同条件 |
| DB | SQLite (host fs) | SQLite (bind mount) |
| ファイル I/O | host 直 | **bind mount** (Mac Docker Desktop で遅い) |
| 計測 worktree | `/Users/.../.wt-perf-measure` | コンテナ内 `/var/www/html` (worktree が bind mount された実体) |

**計測スクリプト**: `var/perf_measure.sh` を Docker 用に最小改造。 内蔵サーバ spawn/kill を削除、 host を環境変数化 (`PERF_HOST=127.0.0.1:80`、 default は container 内)、 warmup 10→20、 `ls` の `set -e` 罠を `find` 置換で修正。

**`PerfTwigExtension` の登録**: §7.6 で「services.yaml に未登録」とあったが、 実際は `services.yaml` の `Eccube\:` resource glob + `autoconfigure: true` で **自動登録済**。 `debug:twig | grep perf_` で `perf_now / perf_log_since / perf_mark` の登録を確認。

### 5.13.2 Docker ベースライン (3 ページ、 商品 52 個復元後)

| ページ | 旧 (Mac mise) | 新 (Docker, 52 商品) | 倍率 |
|---|---|---|---|
| TOP / | 13〜19 ms | **113.63 ms** | 6〜8.7x |
| /products/list (20/ページ) | 33〜43.91 ms | **217.39 ms** | 5〜6.6x |
| /products/detail/2 | 16 ms | **122.54 ms** | 7.6x |

**全部 6〜8 倍重い**。 主因は Mac Docker Desktop の bind mount + Docker bridge networking。 ただし演算が重い部分ほどデルタが少なく、 OS/IO が支配的な部分ほど大きく劣化する非線形。 例: `PCtrl[5b] getForm = 4.39ms 完全一致` (旧新で純粋演算)、 一方 `response→terminate = 0.14ms → 24.41ms (174x)` (php-fpm の post-response phase が本物になる)。

### 5.13.3 TOP の内訳 (Docker)

| 区間 | 旧 (§4.2) | 新 (Docker) | 差 |
|---|---|---|---|
| Listener[main] request→terminate **TOTAL** | 16.2 ms | 74.83 ms | +58.6 ms |
| ├ Kernel boot | 0.55 | 1.12 | +0.6 |
| ├ request→controller | 3.32 | 19.89 | +16.6 |
| ├ controller→response (TopController) | ~5.3 | 30.56 | +25.3 |
| └ response→**terminate** | 0.14 | **24.41** | **+24.3** 🔥 |
| (curl - master TOTAL) HTTP/network | ~2.8 | ~38.8 | +36 |

注目: `response→terminate` が php-fpm 環境で本物の post-response phase として走るため 24.41ms に膨らむ (旧 0.14ms)。 これは Docker 固有のコストで production php-fpm でも発生。

### 5.13.4 商品一覧の内訳 (Docker, 20 商品)

```
ProductController::index             ~82 ms (Docker)
├ PCtrl[1-6] PHP 演算                ~45 ms (55%)
│  ├ [1] searchForm build+handleReq    5.6
│  ├ [2] getQueryBuilder               0.4
│  ├ [3] paginator                     5.6
│  ├ [4] findProductsWithSorted...    18.0
│  ├ [5] AddCartForm × 20             13.0  (5a 5.5 / 5b 4.2 / 5c 3.3)
│  └ [6] createView + return prep      1.4
├ sub-requests (SearchProduct × 2)   ~12.55 ms (15%)
└ default_frame.twig df_TOTAL         32.37 ms (40%)
   ├ df_head (meta/csrf/asset)         1.61
   ├ df_alerts                         0.09
   ├ df_layout_header                 12.87  ← うち sub-req 6.28
   ├ df_main_wrapper (= block main)    8.49  ← list.twig 本体
   │  ├ search nav                       0.20
   │  ├ product grid loop                7.91 (詳細 →5.13.5)
   │  ├ modal                            0.02
   │  └ pager                            0.34
   ├ df_layout_footer                  0.40
   ├ df_drawer                         6.90  ← うち sub-req 6.28
   └ df_end_body                       1.93
```

**注**: `master controller→response` の内側に sub-request が逐次実行で含まれるため、 `default_frame.twig df_TOTAL 32.37` には `Listener[sub] 6.28 × 2 = 12.55` も**含まれる**。 並走ではなく Twig が controller を呼んで待つ構造。

### 5.13.5 product grid loop 内訳 (C1)

20 商品ループの 1 product あたり avg を測定 (n=600 = 30 req × 20 商品)。

| section | avg/product (ms) | × 20 商品 (ms) | grid loop 7.91ms 内比率 |
|---|---|---|---|
| A image (`asset()` + url) | 0.015 | 0.30 | 3.8% |
| B name+desc (`Product.name` + `description_list|purify|nl2br`) | 0.112 | 2.24 | 28.3% |
| C price (`hasProductClass` + `getPrice02IncTax*` + `|price`) | 0.051 | 1.02 | 12.9% |
| **D form** (`form_widget` × 3 + `|trans` × 2 + `form_rest`) | **0.192** | **3.84** | **48.5%** 🔥 |
| 内訳合計 | 0.370 | 7.40 | 93.5% |
| (差: loop制御 overhead) | — | 0.51 | 6.5% |

**§5.12 仮説の検証結果**:

| §5.12 仮説 | 結果 |
|---|---|
| translation 呼び出しが多い | ✅ D form 内に居る |
| **asset URL 生成のコスト** | ❌ **否定 (3.8%)**。 OPcache + FilemtimeVersionStrategy で実は安い |
| **form_widget の再帰展開** | ✅ **最大要因 (48.5%)** |
| include / extends | 別領域 (default_frame.twig 内訳で判明) |

### 5.13.6 D form 内訳 (D1)

D form 内をさらに 4 sub-section に分解 (n=600 per section)。

| sub-section | avg/product (ms) | × 20 商品 (ms) | D form 内比率 |
|---|---|---|---|
| **D3 form_rest** | **0.092** | **1.84** | **38.7%** 🔥 |
| D1 classcategory_widget (ChoiceType × 1〜2) | 0.076 | 1.52 | 31.9% |
| D2 quantity_widget+`'common.quantity'|trans` | 0.034 | 0.68 | 14.3% |
| D4 `'front.product.add_cart'|trans` | 0.008 | 0.16 | 3.4% |

**想定外の発見**: `form_rest` が 38.7% で最重。 AddCartType の hidden field (`product_id` / `ProductClass` + **EntityToIdTransformer** / CSRF token) を全部展開しており、 特に **EntityToIdTransformer が ProductClass を id に逆変換する Doctrine 処理**がコスト源。

### 5.13.7 default_frame.twig 内訳と SearchProduct 二重実行の確定 (E1)

`df_layout_header 12.87 ms` と `df_drawer 6.90 ms` を sub-request 合計 (12.55 ms) と照合:

| section | 実測 | sub-request 寄与 | 純粋 Twig 演算 |
|---|---|---|---|
| df_layout_header | 12.87 | 6.28 (Header 内 SearchProduct) | 6.59 (block.twig + Header 内の他 Block) |
| df_drawer | 6.90 | 6.28 (Drawer 内 SearchProduct) | 0.62 (drawer 自体) |
| **合計** | **19.77** | **12.55** | **7.22** |

**§5.3 / §5.13 の仮説「商品検索フォームが 1 リクで 2 回サブリクエスト発行 (PC/SP レイアウト両方)」が完全確定**。 dtb_block_position 上、 SearchProduct ブロックは `Layout.Header` と `Layout.Drawer` の 2 箇所に配置されている。

### 5.13.8 AddCartForm 関連の総コスト (構築 + 描画)

| 段階 | ms (Docker, 20 商品) |
|---|---|
| **構築 PCtrl[5]** | **13.81〜15.90** (run by run) |
| ├ 5a createNamedBuilder | 5.5〜6.7 |
| ├ 5b getForm (tree resolution) | 4.2〜5.2 |
| └ 5c createView | 3.3〜3.9 |
| **描画 D form** | **4.20〜4.76** |
| ├ D3 form_rest | 1.84 (38.7%) |
| ├ D1 classcategory | 1.52 (31.9%) |
| ├ D2 quantity | 0.68 (14.3%) |
| └ D4 button | 0.16 (3.4%) |
| **AddCartForm 合計** | **~18〜20 ms (ProductController::index の 21〜25%)** |

### 5.13.9 改善 ROI 最終版 (Docker baseline)

| 候補 | 内容 | 削減見込 | 全体比 | 工数 | リスク |
|---|---|---|---|---|---|
| **B0** (§5.3 既出) | **SearchProduct 二重実行解消** (Header または Drawer の片方を削除) | **~6.3 ms** | **2.9%** | 1〜2h | 低 |
| **新規 G** | **form_rest 廃止** (明示的 hidden に置換、 EntityToIdTransformer 回避) | ~1.8 ms | 0.8% | 1h | 低 |
| E (§6.1) | AddCartForm 完全廃止 (HTML + JS POST に置換) | ~18〜20 ms | 8〜10% | 1〜2 日 | 高 (FormExtension プラグイン BC 破壊) |
| 済 | AutoNewItem に `enableResultCache` (PR #34) | 0.5〜1 ms | — | 5 分 | — |

**新発見**: B0 は旧 Mac mise 計測で「~1ms (全体 5%)」と判定されていたが、 **Docker 環境では絶対値 6.3ms (全体 2.9%)** で**圧倒的に高 ROI**。 実装は dtb_block_position の Drawer から SearchProduct ブロックを 1 つ削るだけの可能性が高い (要レイアウト UX 確認)。

### 5.13.10 計測コード状態 (2026-05-28 時点)

list.twig に仕込み済の Twig マーカー:

| label | 領域 |
|---|---|
| `TWIG js block` | `{% block javascript %}` 全体 |
| `TWIG main block total` | `{% block main %}` 全体 |
| `TWIG search nav` | 検索ナビ部分 |
| `TWIG product grid loop` | 商品 for ループ全体 |
| `TWIG modal section` | カートモーダル |
| `TWIG pager include` | pager.twig include |
| `TWIG item A image` 〜 `D form` | 商品 1 件内の 4 セクション (n=600) |
| `TWIG D1 classcategory_widget` 〜 `D4 button_trans` | D form 内訳 |

default_frame.twig に仕込み済:

| label | 領域 |
|---|---|
| `TWIG df_TOTAL` | <html> 全体 |
| `TWIG df_head` | <head>...</head> |
| `TWIG df_alerts` | メンテ/デバッグアラート |
| `TWIG df_layout_header` | Layout.Header block include |
| `TWIG df_main_wrapper` | contents 全体 (block main 含む) |
| `TWIG df_layout_footer` | ContentsBottom + Layout.Footer |
| `TWIG df_drawer` | Drawer block |
| `TWIG df_end_body` | lang.twig + pagetop + asset js |

`var/perf_measure.sh` は Docker 対応版に書き換え済 (host 環境変数 `PERF_HOST` で切替可)。

(注: 旧 §6 改善候補リストは §6.1 に統合・更新済のため削除した)

## 7. 🚪 RESUME HERE — 別セッションで再開する人向け

### 7.1 一行サマリ

**EC-CUBE 4.4 の性能調査 (ec-tune)。 Docker 環境に移行・再計測完了、 Twig render の未調査領域 (§5.12) を §5.13 で完全分解。 SearchProduct 二重実行が Docker 環境で全体 2.9% (6.3ms) と判明、 B0 が最高 ROI 改善候補に再浮上。 PR #34 (AutoNewItem N+1 修正) merge 待ち。**

### 7.2 計測 worktree

```
/Users/daichi_otani/dev/ec-cube/eccube4/.wt-perf-measure   (host)
└─ ブランチ: dev/perf-measure-4.4 (計測専用、 merge 対象外)

Docker container 内: /var/www/html ← 同一の worktree が bind mount された実体
```

**Docker container 内の `.git` ファイルは host のパス (`/Users/daichi_otani/...`) を指しているため、 container 内から `git status/log/diff` は不可**。 git 操作は host shell から行う。

### 7.3 計測インフラ (worktree 内に既に在るもの)

| 成果物 | 用途 |
|---|---|
| `src/Eccube/Kernel.php` 内 perfLog / hrtime | Kernel boot 内訳計測 |
| `src/Eccube/EventListener/PerfMeasureListener.php` | request lifecycle (main / sub 別) + devLog / devLogMs |
| `src/Eccube/Doctrine/Middleware/PerfQueryMiddleware.php` | SQL クエリのフック計測 (controller タグ付) |
| `src/Eccube/Controller/ProductController.php` の PCtrl[1-6] + PCtrl[5a/5b/5c] | 商品一覧内部分解 |
| `src/Eccube/Repository/ProductRepository.php` の FP[A/B/C] | findProductsWithSortedClassCategories 分解 |
| `app/Plugin/PerfDummy/` | プラグイン overhead 検証用ダミー |
| `var/perf_measure.sh` | warmup + 30 計測の自動化 (**Docker 対応版に書き換え済**、 `PERF_HOST` 環境変数で host切替可) |
| `src/Eccube/Twig/Extension/PerfTwigExtension.php` | `services.yaml` 未登録のままだが **autoconfigure で実は自動登録済**、 `perf_now/perf_log_since/perf_mark` 利用可 |
| list.twig マーカー | §5.13.10 参照 (js block / main block / grid loop / item A-D / D1-D4) |
| default_frame.twig マーカー | §5.13.10 参照 (df_head / df_alerts / df_layout_header / df_main_wrapper / df_layout_footer / df_drawer / df_end_body / df_TOTAL) |

### 7.4 環境固有の罠 (再開時に詰まらないために)

**現在は Docker 環境がメイン**。 mise 時代の罠 (下記 1-3) は host で動かす場合のみ参照。

1. **Docker container 内では `http://127.0.0.1:80/` で web 疎通**。 host からは `:8080`。 `perf_measure.sh` のデフォルトは container 内、 host から動かす場合は `PERF_HOST=127.0.0.1:8080 ./var/perf_measure.sh ...`。
2. **OPcache CLI が Off** (Docker)。 `bin/console cache:warmup` で OPcache が効かないので、 web 側 warmup 回数を増やして補正 (現在 20 回)。
3. **`set -euo pipefail` + 空ディレクトリ `ls Dummy*.php`** で silent exit する。 `find` に置換済 (perf_measure.sh)。
4. **`PerfTwigExtension` は autoconfigure で既に登録済**、 §7.6 の旧記述「services.yaml に未登録」は誤り。
5. **`app/Plugin/` と `dtb_plugin` は独立**。 物理配置とは別に DB enable が必要。
6. **`eccube:fixtures:generate` は `--env=dev` 必須**。 例: `php bin/console eccube:fixtures:generate --products=50 --orders=0 --customers=0 --without-image --env=dev --no-interaction`。

**(旧 mise 環境用)**: `~/.local/share/mise/installs/php/8.3.31/conf.d/php.ini` に OPcache 設定済、 PATH に `~/.local/share/mise/shims`、 bash subshell では `source .env`。

### 7.5 直近の作業内容 (時系列)

| 日 | やったこと |
|---|---|
| 5/21〜25 | 計測インフラ構築、 TOP 内訳分解、 AutoNewItem N+1 発見 |
| 5/22 | PR #34 (dotani1111/ec-cube) 作成 — AutoNewItem N+1 修正 |
| 5/25 | プラグイン overhead 検証 (8 fixture + 自作 PerfDummy = +1ms / 3 listener) |
| 5/27 | OPcache 欠落判明 → 修正 (mise php.ini 編集)、 ベースライン 125ms→13ms に |
| 5/28 (前半) | 商品 52 個生成 (`eccube:fixtures:generate` 要 `--env=dev`)、 AddCartForm 内訳分解、 findProducts 内訳分解 |
| 5/28 (後半) | **Docker 環境に移行**、 ベースライン再計測、 §5.13 で Twig render 完全分解 (list.twig + default_frame.twig)、 SearchProduct 二重実行 (Header + Drawer) 確定 |
| **中断時点** | **B0 (SearchProduct 二重実行解消) PoC に着手する前** |

### 7.6 中断時点の状態

- `app/Plugin/PerfDummy` 物理配置あり、 dtb_plugin enable=1
- ProductController.php に PCtrl[1-6] + PCtrl[5a/5b/5c] マーカー入り (計測用残置)
- ProductRepository.php に FP[A/B/C] マーカー入り
- `PerfTwigExtension.php` autoconfigure で **自動登録済** (services.yaml 編集不要だった)
- **list.twig マーカー仕込み済** (js block / main block / search nav / grid loop / modal / pager / item A-D / D1-D4)
- **default_frame.twig マーカー仕込み済** (df_head / df_alerts / df_layout_header / df_main_wrapper / df_layout_footer / df_drawer / df_end_body / df_TOTAL)
- **`var/perf_measure.sh` Docker 対応版**
- dtb_product 52 件 (`eccube:fixtures:generate --products=50`)

### 7.7 次にやること (再開時)

**段階 1 (Twig render プロファイリング) は §5.13 で完了**。 次の選択肢:

**最優先候補 B0: SearchProduct 二重実行解消 (1〜2h、 ROI 最高)**

§5.13.7 で確定: SearchProduct ブロックが `Layout.Header` と `Layout.Drawer` の 2 箇所に配置され、 1 リクで 6.28ms × 2 = 12.55ms かかっている。 片方を削れば全体 2.9% 削減。

実装手順:
1. 管理画面で「コンテンツ管理 > レイアウト管理」を確認、 SearchProduct ブロックの配置を見る
2. DB 直接でも可: `SELECT * FROM dtb_block_position WHERE block_id = (SELECT id FROM dtb_block WHERE file_name = 'search_product')`
3. PC レイアウトと SP レイアウトで Header / Drawer どちらに居るか把握
4. UX 影響を最小化する選択: ヘッダ検索バーは残し、 ドロワー内検索は JS で開閉トグル化、 等
5. 修正後 `perf_measure.sh 0 /` `/products/list` `/products/detail/2` で再計測、 sub-request count = 1 に減ったか確認

**候補 G: form_rest 廃止 (1h、 低リスク低 ROI)**

§5.13.6 で判明: AddCartType の hidden field を `form_rest` で全展開している (per-product 0.092ms × 20 = 1.84ms)。 list.twig で明示的に `form_widget` を必要分だけ呼び、 CSRF token は `csrf_token()` 関数で直接出せば EntityToIdTransformer のコストを丸ごと回避できる可能性。 副作用テストで FormExtension プラグインに影響無いか要確認。

**候補 E: AddCartForm 完全廃止 (1〜2 日、 BC 影響大、 ROI 最大)**

ProductController::index の 21〜25% を占める AddCartForm を HTML + JS POST に置換。 ROI ~18〜20ms (8〜10%)。 ただし FormExtension プラグイン (e.g., プラグインから AddCartType を拡張する例) を破壊する可能性大、 慎重判断。

**方針転換候補**: TOP / 一覧で 19〜33ms (旧 Mac) は実害無いレベル。 production の "本当に重い" ページ (例: マイページ、 注文履歴、 管理画面) のプロファイルに転じるのも選択肢。

### 7.8 全体結論 (current snapshot)

| 領域 | 結論 |
|---|---|
| 元プラン (loadEntityProxies 静的化) | ❌ 投資価値なし、 ボツ |
| TOP 19ms (旧 Mac) / 113ms (Docker) | ✅ 演算自体は健全、 Docker overhead が支配的 |
| AutoNewItem N+1 | ✅ 修正 PR 化 (#34) |
| 商品一覧 旧33〜44ms / 新217ms (Docker) | △ controller 内訳完全特定、 改善候補 B0/G/E |
| プラグイン overhead | ✅ 1listener あたり ~0.1ms、 設計健全 |
| 計測環境 OPcache 欠落 | ✅ 解決 |
| **Twig render 内訳** | **✅ §5.13 で完全特定** |
| **SearchProduct 二重実行** | **✅ Header + Drawer 配置確定、 6.3ms (2.9%)** |
| **AddCartForm 関連コスト** | **✅ 構築+描画で 18〜20ms (21〜25%)** |
| **次の最優先候補** | **🎯 B0 (SearchProduct 二重実行解消、 1〜2h)** |

### 7.9 メモリにある関連情報 (~/.claude/projects/.../memory/)

- `project_plugin_state_independence.md` — app/Plugin と dtb_plugin は独立
- `feedback_perf_measurement_methodology.md` — 5 回計測 + 1 回目除外 + OPcache 確認
- `feedback_no_vendor_symlink.md` — worktree 間で vendor 共有しない、 composer install 派
- `feedback_prefer_worktree.md` — 新作業は worktree で隔離

### 7.10 PR

- https://github.com/dotani1111/ec-cube/pull/34 — AutoNewItem に enableResultCache を追加して N+1 を解消

## 6.1 改善候補リスト (Docker baseline 反映版、 2026-05-28)

優先度順 (絶対値は Docker on Mac、 旧 Mac mise 比は概ね 6 倍):

| 候補 | 内容 | 推定改善幅 (Docker) | 工数 | リスク |
|---|---|---|---|---|
| **済** | AutoNewItem に `enableResultCache` (PR #34) | 0.5〜1 ms | 5分 | 低 |
| **🎯 B0** | **SearchProduct 二重実行解消** (Header/Drawer の片方を削除) | **~6.3 ms (2.9%)** | 1〜2h | 低 |
| **新規 G2** | **form_rest 廃止** (明示 hidden に置換、 EntityToIdTransformer 回避) | ~1.8 ms (0.8%) | 1h | 低 |
| E | AddCartForm × 商品数 の脱 Form 化 (HTML + JS POST) | ~18〜20 ms (8〜10%) | 1〜2日 | 高 (FormExtension BC) |
| B1 | ブロック内 PHP フラグメントキャッシュ | ~6 ms | 1〜2日 | 中 |
| F (旧) | fresh install vs 元 19ms 差の原因調査 | ✅ 解決済 (OPcache 欠落) | — | — |
| G (旧) | plugin overhead 検出インフラ常設 | (定常運用に効く) | 2日 | 低 |
| 撤回 | E1: バリ商品の AddCartForm 削除 | ❌ UX 破壊 | — | — |

## 8. このブランチの扱い

`dev/perf-measure-4.4` は計測専用。 merge 対象外。

成果物として残す価値があるもの:

- 本ファイル (PERF_INVESTIGATION_2026-05-21.md)
- `PerfMeasureListener.php` のスニペット (再計測時に活用)
- `var/perf_measure.sh` (再計測スクリプト)

worktree は調査完了後に削除予定。

## 9. 次のステップ候補

1. **🎯 B0**: SearchProduct 二重実行解消 (1〜2h、 §5.13.7 で根拠確定、 ROI 最高 2.9%)
2. **G2**: form_rest 廃止 (1h、 ROI 0.8%、 副作用テスト要)
3. **E**: AddCartForm 脱 Form 化 (1〜2日、 ROI 8〜10%、 BC 影響大)
4. **方針転換**: TOP / 一覧 / 詳細はもう十分掘った、 マイページ・注文履歴・管理画面のプロファイルに転じる

**作業再開時の起点**: §7.7 を最初に読む。 計測コードはすべて残してあるので `bash var/perf_measure.sh 0 /products/list` で即時再現可能。

---

**作成日**: 2026-05-21
**作成者**: daichi_otani + Claude (Opus 4.7)
**関連ブランチ**: `dev/perf-measure-4.4` (計測専用、 merge 対象外)
