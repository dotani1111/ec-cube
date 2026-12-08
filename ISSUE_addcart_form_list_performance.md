# 商品一覧ページの AddCartForm レンダリングコスト改善について議論したい

## 概要

EC-CUBE 4.4 の商品一覧ページ (`/products/list`) において、 各商品ごとに生成される `AddCartType` フォーム (規格選択 + 数量 + カート追加ボタン) が応答時間の **約 20〜25%** を占めていることを計測で確認しました。

UX を維持する案・崩す案・中間案で複数のアプローチがあり、 どの方向で進めるべきかコミュニティの意見を聞きたいです。

## 背景・現状の実装

商品一覧ページでは、 表示する全商品 (デフォルト 20件/ページ) に対して `AddCartType` をループで構築し、 `form_widget` / `form_rest` で個別にレンダリングしています。

```php
// src/Eccube/Controller/ProductController.php (簡略化)
foreach ($pagination as $Product) {
    $builder = $this->formFactory->createNamedBuilder('', AddCartType::class, null, [
        'product' => $Product,
    ]);
    $forms[$Product->getId()] = $builder->getForm()->createView();
}
```

`AddCartType` の構成:
- `product_id` (HiddenType)
- `ProductClass` (HiddenType + EntityToIdTransformer)
- `quantity` (IntegerType、 在庫あり時のみ)
- `classcategory_id1` (ChoiceType、 規格 1 軸ありの時のみ)
- `classcategory_id2` (ChoiceType、 規格 2 軸ありの時のみ)

これによって、 ユーザは**詳細ページに遷移せずに一覧から直接カート追加できる**という UX が実現されています。

## 計測データ

EC-CUBE 4.4 の dev/perf-measure-4.4 ブランチ (計測専用) にて、 Docker 環境 (PHP 8.3.31 + OPcache、 商品 52 件、 規格あり 19 / なし 1 構成、 ページ表示 20 商品) で実施。

### `/products/list` の応答時間内訳 (warm, 30 req 平均)

```
ProductController::index           ~82 ms
├ PCtrl[1-6] PHP 演算              ~45 ms (55%)
│  ├ [1] searchForm build           5.6
│  ├ [3] paginator                  5.6
│  ├ [4] findProductsWithSorted... 18.0
│  ├ [5] AddCartForm × 20          13.8  ← 🔥
│  │  ├ 5a createNamedBuilder       5.5
│  │  ├ 5b getForm                  4.2
│  │  └ 5c createView               3.3
│  └ [6] createView + return        1.4
├ sub-requests (SearchProduct × 2) ~12.5 ms (15%)
└ default_frame.twig 等             ~25 ms (30%)
   └ list.twig main block (描画)    8.5
      └ product grid loop           7.9
         └ item D form (× 20)       4.8  ← 🔥
            ├ D3 form_rest          1.84  (38%) ← EntityToIdTransformer
            ├ D1 classcategory      1.52  (32%) ← ChoiceType widget
            ├ D2 quantity+trans     0.68  (14%)
            └ D4 button trans       0.16   (3%)
```

### AddCartForm 関連の合計

| 段階 | コスト |
|---|---|
| 構築 (PCtrl[5]) | 13.81 ms |
| 描画 (D form) | 4.76 ms |
| **合計** | **~18.6 ms (ProductController の 22%)** |

旧来の Mac mise PHP (Docker 抜き) 環境では `/products/list` 全体が 33〜44 ms、 うち AddCartForm 関連が 10ms 強だったため、 production 環境想定でも **5〜10ms 程度**は AddCartForm が占有しています。

## ボトルネックの構造的原因

`AddCartType` を **1 商品 = 1 form** で構築するため、 表示商品数に応じて線形に劣化します。

20 商品ページの場合 (fixture 規格構成: 規格なし 1 / 規格 1 軸 10 / 規格 2 軸 9):

| 内訳 | コスト推定 |
|---|---|
| 構造コスト (1 商品 1 form のオーバーヘッド) | ~11.6 ms (62%) |
| 規格あり商品の ChoiceType 追加コスト | ~9.3 ms (50%) |
| 合計 | ~18.6 ms (重複領域あり) |

つまり、 「**form の個数 × 1 form あたりコスト**」の両方が線形に効いており、 商品数が増えるほど影響が大きくなります。 1 ページ表示件数を 40 に増やすと約 37 ms に膨らむ計算です。

特に重い処理:
- **EntityToIdTransformer**: `form_rest` 出力時に `ProductClass` エンティティを id に逆変換するため Doctrine UnitOfWork を参照
- **ChoiceType の `getClassCategories1AsFlip()`**: 全 ClassCategory を traverse して連想配列構築
- **Symfony Form のインスタンス化コスト**: FormBuilder / FormTree / FormView の生成が商品数ぶん発生

## 改善案

UX 影響・実装コスト・BC 影響でトレードオフが分かれるため、 まず複数案を列挙します。

### 案 A: lazy modal (1 アクション挟む)

一覧では「規格を選んでカートへ」ボタンを表示し、 クリック時に JavaScript でモーダル/インライン展開し、 既存の `productsClassCategories` JSON を使って `<select>` を動的構築する。

- 削減見込: **~18 ms (22%)**
- 工数: ~1 日
- BC 影響: ほぼ無し (`AddCartType` は POST 受け側で生き続ける)
- UX 影響: **規格あり商品で +1 クリック**
- 規格なし商品の挙動: 現状維持 (inline 数量 + button)

**長所**: サーバ通信を追加せず JS 完結。 既存の `eccube.productsClassCategories` 仕組みを流用できる。

**短所**: 規格あり商品 (デフォルト fixture では 95%) で 1 クリック余計に必要になる。 既存ユーザの操作感が変わる。

### 案 B: form_widget だけ HTML 手書きに置換 (E-render)

サーバ側の Form 構築は維持し、 list.twig の `form_widget` / `form_rest` を手書き HTML (`<select>` / `<input>`) に置換。 CSRF token は `csrf_token('add_cart')` で手動 emit。

- 削減見込: ~6.5 ms (D form 描画 + 5c createView の一部)
- 工数: 半日
- BC 影響: 無し
- UX 影響: **無し**

**長所**: 低リスク、 UX 不変。

**短所**: 削減幅が小さく、 構築側 (PCtrl[5] 13.8ms) は丸ごと残る。

### 案 C: AddCartType 完全廃止 + raw POST handler (E-full)

`AddCartType` をフロントから削除し、 POST 受け側も raw POST handler に置換。 quantity・classcategory・CSRF は手動バリデーション。

- 削減見込: ~20 ms
- 工数: 1〜2 日
- BC 影響: **高** (`AddCartType` を form_extension で拡張するプラグインが破壊される)
- UX 影響: 無し

**長所**: 最大の削減幅、 コードがシンプルになる。

**短所**: プラグインエコシステムへの影響大、 慎重な deprecation 経路が必要。

### 案 D: 一覧での規格選択 UX を廃止 (詳細ページ誘導)

規格あり商品は一覧でカート追加できなくし、 「詳細を見る」ボタンのみにする。

- 削減見込: ~9 ms (規格あり商品分の ChoiceType コスト)
- 工数: 半日
- BC 影響: 低
- UX 影響: **大** (一覧 → 直接カート不可、 詳細ページ経由が必須)

**長所**: シンプル、 Amazon 等の主要 EC サイトと同じパターン。

**短所**: EC-CUBE 独自の「一覧から即追加」UX を捨てることになる。

### 案 E: 1 ページ 1 form 化 (E-no-build)

`AddCartType` を 1 ページに 1 つだけ構築し、 product_id をボタン側で持つ。

- 削減見込: ~14 ms
- 工数: 1 日
- BC 影響: 中
- UX 影響: 無し

**長所**: UX 不変で大きな削減幅。

**短所**: ChoiceType の choices は商品ごとに違うので、 「1 form を全商品で共有」する設計に工夫が必要 (POST 時に動的に再構築する等)。

## 議論したい論点

1. **UX 維持の優先度**: 案 A の「規格あり商品で +1 クリック」は許容できるか？ それとも案 B / E のように完全に UX 不変であるべきか？
2. **一覧からの規格選択 UX の実利用率**: そもそも一覧ページで規格選択 → カート追加するユーザはどれくらいいるか？ (実利用率次第で案 D も検討余地あり)
3. **プラグインエコシステムへの影響**: 案 C を選んだ場合、 `AddCartType` を拡張しているプラグインの数を把握したい (4.4 公式プラグインで該当があれば共有願います)。
4. **詳細ページとの整合性**: 詳細ページの AddCartForm は 1 件分のみなので軽い (~0.7ms)。 この方針を一覧でも踏襲 (= 案 D) すべきか？
5. **将来の拡張**: 1 ページ表示件数を増やせる管理画面オプションが追加された場合、 現状の実装はスケールしない (40 件で ~37 ms)。 スケーラビリティを優先するなら案 A / C / E。

## 補足: 計測条件

- 計測ブランチ: `dev/perf-measure-4.4` (merge 対象外、 計測コードを仕込んだ専用ブランチ)
- 環境: Docker (nginx + php-fpm + SQLite)、 PHP 8.3.31 + OPcache、 APP_ENV=prod
- 計測手法: warmup 20 → 計測 30 リクエスト、 30 req 平均値
- 関連調査ファイル: `PERF_INVESTIGATION_2026-05-21.md` (計測の詳細プロセス)
- 関連 PR: #34 (AutoNewItem の N+1 解消、 別の hotspot に対する修正)

## 一旦の方向感

実装難度と削減幅を勘案すると **案 A (lazy modal)** が筋がよさそうですが、 UX への影響をどう評価するかで判断が変わるため、 まずコミュニティ側の声を聞かせていただきたいです。

特に、 「一覧ページから規格を選んでカート追加する操作はよく使うか」 という観点でフィードバックいただけると判断材料になります。
